import { useState, useMemo, useEffect } from "react";
import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import { useNavigate, useSearchParams } from "react-router-dom";
import {
  ChevronLeft, ChevronRight, Search, HeartPulse, User as UserIcon,
  CalendarDays, FileText, CheckCircle2, Check, Loader2, ShieldCheck,
  Brain, Bone, Smile, Baby, Star, Clock,
} from "lucide-react";
import {
  format, addMonths, subMonths, startOfMonth, endOfMonth, eachDayOfInterval,
  isBefore, isSameDay, startOfToday, getDay,
} from "date-fns";
import { vi } from "date-fns/locale";
import { api } from "../../services/api";
import PublicNavbar from "../../components/PublicNavbar";
import WaitlistPanel from "../../components/WaitlistPanel";
import type { Specialty, Doctor, PatientProfile, PatientStats, IconComponent } from "../../types";
import { getApiErrorMessage } from "../../utils/apiError";

/**
 * Trang đặt lịch khám - wizard 5 bước, dữ liệu thật từ database.
 *
 * Lưu ý phạm vi: 1 số chi tiết trong bản thiết kế gốc (tên bệnh viện, số sao
 * đánh giá, nhãn triệu chứng riêng của bác sĩ, badge "Hôm nay có lịch") chưa
 * có cột dữ liệu tương ứng trong database nên tạm ẩn thay vì hiển thị giả.
 * Thông tin bệnh nhân được điền sẵn từ hồ sơ đã lưu, có thể chỉnh sửa tại
 * bước Thông tin; các cập nhật được lưu lại cùng hồ sơ khi đặt lịch thành công.
 */

const SPECIALTY_ICON: Record<string, { icon: IconComponent; bg: string; fg: string }> = {
  "noi-tong-quat": { icon: HeartPulse, bg: "bg-blue-50", fg: "text-blue-500" },
  "nhi-khoa": { icon: Baby, bg: "bg-emerald-50", fg: "text-emerald-500" },
  "san-phu-khoa": { icon: HeartPulse, bg: "bg-pink-50", fg: "text-pink-500" },
  "da-lieu": { icon: Smile, bg: "bg-amber-50", fg: "text-amber-500" },
  "tai-mui-hong": { icon: Brain, bg: "bg-violet-50", fg: "text-violet-500" },
  "rang-ham-mat": { icon: Bone, bg: "bg-cyan-50", fg: "text-cyan-500" },
};

const STEPS = [
  { key: 1, label: "Chuyên khoa", icon: HeartPulse },
  { key: 2, label: "Bác sĩ", icon: UserIcon },
  { key: 3, label: "Ngày & Giờ", icon: CalendarDays },
  { key: 4, label: "Thông tin", icon: FileText },
  { key: 5, label: "Xác nhận", icon: CheckCircle2 },
] as const;

const WEEKDAYS = ["T2", "T3", "T4", "T5", "T6", "T7", "CN"];
const APPOINTMENT_TYPES = [
  { key: "quick_followup", label: "Khám nhanh", duration: 15 },
  { key: "deep_consultation", label: "Khám kỹ, chuyên sâu", duration: 30 },
] as const;
type AppointmentType = (typeof APPOINTMENT_TYPES)[number]["key"];

interface PatientInfoForm {
  full_name: string;
  date_of_birth: string;
  gender: string;
  phone: string;
  address: string;
  blood_type: string;
  allergies: string;
  symptom: string;
  note: string;
}

export default function BookAppointment() {
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const [searchParams] = useSearchParams();
  const [step, setStep] = useState(1);

  const [specialtyId, setSpecialtyId] = useState<number | null>(null);
  const [specialtySearch, setSpecialtySearch] = useState("");
  const [doctorId, setDoctorId] = useState<number | null>(null);
  const [appointmentType, setAppointmentType] = useState<AppointmentType>("quick_followup");
  const [doctorTab, setDoctorTab] = useState<"all" | "featured">("all");
  const [visibleMonth, setVisibleMonth] = useState(startOfToday());
  const [selectedDate, setSelectedDate] = useState<Date | null>(null);
  const [selectedSlot, setSelectedSlot] = useState<string | null>(null);
  const [formOverrides, setFormOverrides] = useState<Partial<PatientInfoForm>>({});
  const [bookedAppointmentId, setBookedAppointmentId] = useState<number | null>(null);
  const [slotHold, setSlotHold] = useState<{ id: number; expires_at: string } | null>(null);
  const [bookingNeedsApproval, setBookingNeedsApproval] = useState(false);
  const [bookingWarning, setBookingWarning] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  const { data: patientProfileData } = useQuery({
    queryKey: ["patients", "me"],
    queryFn: async () =>
      (await api.get<{ patient: PatientProfile; stats: PatientStats }>("/patients/me")).data,
  });
  const patientProfile = patientProfileData?.patient;
  const form: PatientInfoForm = {
    full_name: patientProfile?.full_name ?? "",
    date_of_birth: patientProfile?.date_of_birth?.slice(0, 10) ?? "",
    gender: patientProfile?.gender ?? "",
    phone: patientProfile?.user?.phone ?? "",
    address: patientProfile?.address ?? "",
    blood_type: patientProfile?.blood_type ?? "",
    allergies: patientProfile?.patient_allergies?.map((allergy) => allergy.allergen).join(", ") ?? "",
    symptom: "",
    note: "",
    ...formOverrides,
  };

  // Nếu truy cập /patient/book?doctor=<id> thì tự động chọn chuyên khoa + bác sĩ tương ứng
  useEffect(() => {
    const doctorParam = searchParams.get("doctor");
    if (!doctorParam) return;
    const id = parseInt(doctorParam, 10);
    if (!id) return;
    if (doctorId === id) return; // đã set rồi

    let active = true;
    api.get<{ doctor: Doctor }>(`/doctors/${id}`).then(({ data }) => {
      if (!active) return;
      const doc = data.doctor;
      if (!doc) return;
      if (doc.specialty?.id) {
        setSpecialtyId(doc.specialty.id);
      }
      setDoctorId(doc.id);
      setStep(2); // đưa người dùng đến bước chọn bác sĩ (đã chọn sẵn)
    }).catch(() => {
      if (active) setError("Không thể tải thông tin bác sĩ đã chọn. Vui lòng chọn bác sĩ từ danh sách.");
    });
    return () => {
      active = false;
    };
  }, [doctorId, searchParams]);

  const { data: specialties } = useQuery({
    queryKey: ["specialties"],
    queryFn: async () => (await api.get<{ specialties: Specialty[] }>("/specialties")).data.specialties,
  });

  const { data: doctors } = useQuery({
    queryKey: ["doctors", specialtyId],
    queryFn: async () =>
      (await api.get<{ doctors: Doctor[] }>("/doctors", { params: { specialty_id: specialtyId } })).data.doctors,
    enabled: !!specialtyId,
  });

  const { data: slots, isFetching: slotsLoading } = useQuery({
    queryKey: ["slots", doctorId, selectedDate ? format(selectedDate, "yyyy-MM-dd") : null, appointmentType],
    queryFn: async () =>
      (await api.get<{ slots: { start: string; end: string }[] }>(`/doctors/${doctorId}/available-slots`, {
        params: {
          date: format(selectedDate as Date, "yyyy-MM-dd"),
          appointment_type: appointmentType,
        },
      })).data.slots,
    enabled: !!doctorId && !!selectedDate,
  });

  const selectedSpecialty = specialties?.find((s) => s.id === specialtyId);
  const selectedDoctor = doctors?.find((d) => d.id === doctorId);

  const filteredSpecialties = useMemo(
    () => specialties?.filter((s) => s.name.toLowerCase().includes(specialtySearch.toLowerCase())),
    [specialties, specialtySearch]
  );

  const sortedDoctors = useMemo(() => {
    if (!doctors) return [];
    if (doctorTab === "featured") {
      return [...doctors].sort(
        (a, b) => (b.doctor_profile?.years_of_experience ?? 0) - (a.doctor_profile?.years_of_experience ?? 0)
      );
    }
    return doctors;
  }, [doctors, doctorTab]);

  const bookMutation = useMutation({
    mutationFn: async () => {
      const symptomAndNote = [form.symptom, form.note].filter(Boolean).join(" — ");
      const { data } = await api.post<{
        appointment: { id: number; status: string };
        notification_status: "queued";
      }>("/appointments", {
        doctor_id: doctorId,
        specialty_id: specialtyId,
        appointment_type: appointmentType,
        scheduled_at: selectedSlot,
        hold_id: slotHold?.id,
        patient_note: symptomAndNote,
        // Các trường dưới đây được backend lưu thật vào hồ sơ bệnh nhân
        // (bảng patients + patient_allergies), không chỉ hiển thị tạm trên UI.
        full_name: form.full_name,
        date_of_birth: form.date_of_birth,
        gender: form.gender,
        phone: form.phone,
        address: form.address,
        blood_type: form.blood_type,
        allergies: form.allergies,
      });
      return {
        appointment: data.appointment,
        notificationStatus: data.notification_status,
      };
    },
    onSuccess: async (result) => {
      setSlotHold(null);
      setBookedAppointmentId(result.appointment.id);
      setBookingNeedsApproval(result.appointment.status === "pending");
      setBookingWarning(result.notificationStatus === "queued"
        ? "Lịch đã được lưu thành công. Thông báo đã được xếp để gửi."
        : null);
      await queryClient.invalidateQueries({ queryKey: ["appointments"] });
      await queryClient.invalidateQueries({ queryKey: ["patients", "me"] });
      await queryClient.invalidateQueries({ queryKey: ["slots"] });
    },
    onError: (err: unknown) => {
      setError(getApiErrorMessage(err, "Đặt lịch thất bại, vui lòng thử lại."));
    },
  });

  const holdMutation = useMutation({
    mutationFn: async () => {
      const { data } = await api.post<{ hold: { id: number; expires_at: string } }>("/appointments/holds", {
        doctor_id: doctorId,
        appointment_type: appointmentType,
        scheduled_at: selectedSlot,
      });
      return data.hold;
    },
    onSuccess: (hold) => {
      setSlotHold(hold);
      setError(null);
      setStep(4);
    },
    onError: (err: unknown) => {
      setError(getApiErrorMessage(err, "Không thể giữ khung giờ, vui lòng chọn giờ khác."));
    },
  });

  function goNext() {
    setError(null);
    if (step === 3) {
      holdMutation.mutate();
      return;
    }
    setStep((s) => Math.min(s + 1, 5));
  }
  function goBack() {
    setError(null);
    setStep((s) => Math.max(s - 1, 1));
  }

  const canProceed =
    (step === 1 && !!specialtyId) ||
    (step === 2 && !!doctorId) ||
    (step === 3 && !!selectedSlot) ||
    (step === 4 && !!form.full_name && !!form.date_of_birth && !!form.gender && !!form.phone && !!form.symptom);

  // ---- Calendar tính toán ----
  const monthStart = startOfMonth(visibleMonth);
  const monthEnd = endOfMonth(visibleMonth);
  const daysInMonth = eachDayOfInterval({ start: monthStart, end: monthEnd });
  const leadingBlanks = (getDay(monthStart) + 6) % 7; // Thứ 2 là ngày đầu tuần

  return (
    <div className="min-h-screen bg-gray-50">
      <PublicNavbar />

      {/* Hero + Stepper */}
      <section className="bg-darkbg py-10">
        <div className="max-w-6xl mx-auto px-4 lg:px-8 text-center">
          <span className="inline-flex items-center gap-2 text-xs font-medium tracking-wide text-blue-300 bg-blue-500/10 border border-blue-400/20 rounded-full px-3 py-1.5">
            <span className="w-1.5 h-1.5 rounded-full bg-blue-400" /> ĐẶT LỊCH KHÁM BỆNH TRỰC TUYẾN
          </span>
          <h1 className="mt-4 font-display text-3xl sm:text-4xl font-medium text-white">
            Tìm bác sĩ &amp; đặt lịch trong <span className="text-primary">5 phút</span>
          </h1>
          <p className="mt-2 text-sm text-gray-400">
            Miễn phí · Xác nhận ngay · Hủy dễ dàng · {doctors?.length ? `${doctors.length}+` : "200+"} bác sĩ chuyên khoa
          </p>

          <div className="mt-8 flex items-center justify-center gap-1 overflow-x-auto">
            {STEPS.map((s, i) => {
              const Icon = s.icon;
              const isDone = step > s.key;
              const isCurrent = step === s.key;
              return (
                <div key={s.key} className="flex items-center">
                  <div className="flex flex-col items-center gap-1.5 w-20 shrink-0">
                    <div
                      className={`w-11 h-11 rounded-xl flex items-center justify-center transition-colors ${
                        isDone
                          ? "bg-success text-white"
                          : isCurrent
                          ? "bg-primary text-white"
                          : "bg-white/10 text-gray-500"
                      }`}
                    >
                      {isDone ? <Check className="w-5 h-5" /> : <Icon className="w-5 h-5" />}
                    </div>
                    <span className={`text-xs font-medium ${isCurrent ? "text-white" : "text-gray-500"}`}>
                      {s.label}
                    </span>
                  </div>
                  {i < STEPS.length - 1 && (
                    <div className={`w-8 sm:w-14 h-px ${isDone ? "bg-success" : "bg-white/15"}`} />
                  )}
                </div>
              );
            })}
          </div>
        </div>
      </section>

      {/* Content */}
      <div className="max-w-6xl mx-auto px-4 lg:px-8 py-8 grid lg:grid-cols-[1fr_320px] gap-6 items-start">
        <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-6 sm:p-8 min-h-[420px]">
          {error && <div className="mb-4 text-sm text-danger bg-danger/10 rounded-lg px-3 py-2">{error}</div>}

          {/* ---- STEP 1: Chuyên khoa ---- */}
          {step === 1 && (
            <div>
              <h2 className="font-display text-2xl font-medium text-gray-900">Chọn chuyên khoa</h2>
              <p className="text-sm text-gray-500 mt-1">Chuyên khoa phù hợp với tình trạng sức khỏe của bạn</p>

              <div className="mt-5 relative">
                <Search className="w-4 h-4 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2" />
                <input
                  value={specialtySearch}
                  onChange={(e) => setSpecialtySearch(e.target.value)}
                  placeholder="Tìm chuyên khoa..."
                  className="w-full rounded-lg border border-gray-200 pl-9 pr-3 py-2.5 text-sm"
                />
              </div>

              <div className="mt-5 grid sm:grid-cols-2 gap-3">
                {filteredSpecialties?.map((s) => {
                  const meta = SPECIALTY_ICON[s.slug] ?? { icon: HeartPulse, bg: "bg-blue-50", fg: "text-blue-500" };
                  const Icon = meta.icon;
                  const active = specialtyId === s.id;
                  return (
                    <button
                      key={s.id}
                      onClick={() => {
                        setSpecialtyId(s.id);
                        setDoctorId(null);
                      }}
                      className={`flex items-center gap-3 text-left border rounded-xl p-4 transition-colors ${
                        active ? "border-primary bg-primary/5" : "border-gray-200 hover:border-primary/40"
                      }`}
                    >
                      <span className={`w-10 h-10 rounded-lg ${meta.bg} ${meta.fg} flex items-center justify-center shrink-0`}>
                        <Icon className="w-5 h-5" />
                      </span>
                      <div>
                        <p className="font-semibold text-gray-900 text-sm">{s.name}</p>
                      </div>
                    </button>
                  );
                })}
              </div>

            </div>
          )}

          {/* ---- STEP 2: Bác sĩ ---- */}
          {step === 2 && (
            <div>
              <h2 className="font-display text-2xl font-medium text-gray-900">Chọn bác sĩ</h2>
              <p className="text-sm text-gray-500 mt-1">Xem hồ sơ để tìm bác sĩ phù hợp</p>

              <div className="mt-5 flex items-center gap-2">
                {[
                  { key: "all", label: "Tất cả" },
                  { key: "featured", label: "Kinh nghiệm nhiều nhất" },
                ].map((t) => (
                  <button
                    key={t.key}
                    onClick={() => setDoctorTab(t.key as "all" | "featured")}
                    className={`text-sm font-medium px-3 py-1.5 rounded-full border ${
                      doctorTab === t.key ? "border-primary text-primary bg-primary/5" : "border-gray-200 text-gray-500"
                    }`}
                  >
                    {t.label}
                  </button>
                ))}
                <span className="ml-auto text-xs text-gray-400">{sortedDoctors.length} bác sĩ</span>
              </div>

              <div className="mt-4 space-y-3">
                {sortedDoctors.map((d) => {
                  const active = doctorId === d.id;
                  return (
                    <button
                      key={d.id}
                      onClick={() => setDoctorId(d.id)}
                      className={`w-full flex items-center gap-4 text-left border rounded-xl p-4 transition-colors ${
                        active ? "border-primary bg-primary/5" : "border-gray-200 hover:border-primary/40"
                      }`}
                    >
                      <div className="w-14 h-14 rounded-full bg-gradient-to-br from-blue-50 to-gray-100 flex items-center justify-center text-gray-300 shrink-0">
                        <UserIcon className="w-6 h-6" />
                      </div>
                      <div className="flex-1 min-w-0">
                        <p className="font-semibold text-gray-900">{d.doctor_profile?.display_name}</p>
                        <p className="text-xs text-gray-500">
                          {d.specialty?.name} · {d.doctor_profile?.years_of_experience} năm kinh nghiệm
                          {d.doctor_profile?.hospital_name ? ` · ${d.doctor_profile.hospital_name}` : ""}
                        </p>
                        {d.doctor_profile?.specialty_tags && (
                          <div className="flex gap-1.5 mt-1.5 flex-wrap">
                            {d.doctor_profile.specialty_tags.split(",").map((tag) => (
                              <span key={tag} className="text-[11px] px-2 py-0.5 rounded-full border border-gray-200 text-gray-500">
                                {tag.trim()}
                              </span>
                            ))}
                          </div>
                        )}
                        {typeof d.rating_average === "number" && (
                          <p className="flex items-center gap-1 text-xs text-amber-500 mt-1.5">
                            <Star className="w-3.5 h-3.5 fill-current" /> {d.rating_average.toFixed(1)}
                            <span className="text-gray-400">({d.rating_count})</span>
                          </p>
                        )}
                      </div>
                      <div className="text-right shrink-0">
                        <p className="font-semibold text-primary text-sm">
                          {d.doctor_profile?.consultation_fee?.toLocaleString("vi-VN")}đ
                        </p>
                      </div>
                    </button>
                  );
                })}
                {sortedDoctors.length === 0 && (
                  <p className="text-sm text-gray-400 text-center py-8">Chưa có bác sĩ nào trong chuyên khoa này.</p>
                )}
              </div>
            </div>
          )}

          {/* ---- STEP 3: Ngày & giờ ---- */}
          {step === 3 && (
            <div>
              <h2 className="font-display text-2xl font-medium text-gray-900">Chọn ngày &amp; giờ khám</h2>
              <p className="text-sm text-gray-500 mt-1">Chọn thời điểm phù hợp với lịch trình của bạn</p>

              <div className="mt-5 border border-gray-100 rounded-2xl p-5">
                <div className="flex items-center justify-between mb-4">
                  <button
                    onClick={() => setVisibleMonth((m) => subMonths(m, 1))}
                    className="w-8 h-8 rounded-lg border border-gray-200 flex items-center justify-center hover:bg-gray-50"
                  >
                    <ChevronLeft className="w-4 h-4" />
                  </button>
                  <p className="font-display font-medium text-gray-900">
                    {format(visibleMonth, "'Tháng' M yyyy", { locale: vi })}
                  </p>
                  <button
                    onClick={() => setVisibleMonth((m) => addMonths(m, 1))}
                    className="w-8 h-8 rounded-lg border border-gray-200 flex items-center justify-center hover:bg-gray-50"
                  >
                    <ChevronRight className="w-4 h-4" />
                  </button>
                </div>

                <div className="grid grid-cols-7 gap-1 text-center text-xs text-gray-400 mb-2">
                  {WEEKDAYS.map((w) => (
                    <div key={w}>{w}</div>
                  ))}
                </div>

                <div className="grid grid-cols-7 gap-1">
                  {Array.from({ length: leadingBlanks }).map((_, i) => (
                    <div key={`blank-${i}`} />
                  ))}
                  {daysInMonth.map((day) => {
                    const isPast = isBefore(day, startOfToday());
                    const isSelected = selectedDate && isSameDay(day, selectedDate);
                    return (
                      <button
                        key={day.toISOString()}
                        disabled={isPast}
                        onClick={() => {
                          setSelectedDate(day);
                          setSelectedSlot(null);
                        }}
                        className={`aspect-square rounded-lg text-sm flex items-center justify-center transition-colors ${
                          isPast
                            ? "text-gray-300 cursor-not-allowed"
                            : isSelected
                            ? "bg-primary text-white font-semibold"
                            : "hover:bg-primary/10 text-gray-700"
                        }`}
                      >
                        {format(day, "d")}
                      </button>
                    );
                  })}
                </div>

                <h3 className="font-semibold text-gray-900 mt-7">Loại hình khám</h3>
                <p className="text-sm text-gray-500 mt-1">Thời lượng và khung giờ trống sẽ được tính theo lựa chọn này.</p>
                <div className="mt-3 grid sm:grid-cols-2 gap-3">
                  {APPOINTMENT_TYPES.map((type) => (
                    <button
                      key={type.key}
                      type="button"
                      onClick={() => {
                        setAppointmentType(type.key);
                        setSelectedSlot(null);
                      }}
                      className={`flex items-center justify-between text-left border rounded-xl p-3 ${
                        appointmentType === type.key
                          ? "border-primary bg-primary/5"
                          : "border-gray-200 hover:border-primary/40"
                      }`}
                    >
                      <span className="font-medium text-sm text-gray-900">{type.label}</span>
                      <span className="text-xs text-gray-500">{type.duration} phút</span>
                    </button>
                  ))}
                </div>
              </div>

              {selectedDate && (
                <div className="mt-5">
                  <p className="text-sm font-medium text-gray-700 mb-2">
                    Khung giờ trống - {format(selectedDate, "EEEE, dd/MM/yyyy", { locale: vi })}
                  </p>
                  {slotsLoading && <div className="skeleton h-16 w-full" />}
                  <div className="grid grid-cols-3 sm:grid-cols-4 gap-2">
                    {slots?.map((s) => (
                      <button
                        key={s.start}
                        onClick={() => setSelectedSlot(s.start)}
                        className={`text-sm px-2 py-2 rounded-lg border transition-colors ${
                          selectedSlot === s.start
                            ? "border-primary bg-primary text-white"
                            : "border-gray-200 hover:bg-gray-50"
                        }`}
                      >
                        {format(new Date(s.start), "HH:mm")}
                      </button>
                    ))}
                  </div>
                  {slots?.length === 0 && !slotsLoading && (
                    <p className="text-sm text-gray-400 mt-2">
                      Không còn khung giờ trống trong ngày này.
                    </p>
                  )}
                  {doctorId && (
                    <WaitlistPanel
                      doctorId={doctorId}
                      date={format(selectedDate, "yyyy-MM-dd")}
                      appointmentType={appointmentType}
                      noSlots={!slotsLoading && slots?.length === 0}
                      onAccepted={(appointment, notificationWarning) => {
                        setBookedAppointmentId(appointment.id);
                        setBookingNeedsApproval(appointment.status === "pending");
                        setBookingWarning(notificationWarning ?? null);
                        setStep(5);
                      }}
                    />
                  )}
                </div>
              )}
            </div>
          )}

          {/* ---- STEP 4: Thông tin bệnh nhân ---- */}
          {step === 4 && (
            <div>
              <h2 className="font-display text-2xl font-medium text-gray-900">Thông tin bệnh nhân</h2>
              <p className="text-sm text-gray-500 mt-1">Điền đầy đủ để bác sĩ chuẩn bị tốt nhất cho buổi khám</p>

              <p className="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">
                Khung giờ đang được giữ tối đa 5 phút. Hoàn tất xác nhận trước khi hết thời gian giữ chỗ.
              </p>
              <p className="flex items-center gap-1.5 text-xs text-primary bg-primary/5 rounded-lg px-3 py-2 mt-4">
                <ShieldCheck className="w-3.5 h-3.5" /> Thông tin bảo mật theo tiêu chuẩn y tế. Không chia sẻ với bên thứ ba.
              </p>

              <div className="mt-5 grid sm:grid-cols-2 gap-4">
                <div>
                  <label className="block text-sm font-medium text-gray-700 mb-1">Họ và tên *</label>
                  <input
                    value={form.full_name}
                    onChange={(e) => setFormOverrides((f) => ({ ...f, full_name: e.target.value }))}
                    placeholder="Nguyễn Văn An"
                    className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                  />
                </div>
                <div>
                  <label className="block text-sm font-medium text-gray-700 mb-1">Số điện thoại *</label>
                  <input
                    value={form.phone}
                    onChange={(e) => setFormOverrides((f) => ({ ...f, phone: e.target.value }))}
                    placeholder="09xxxxxxxx"
                    className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                  />
                </div>
                <div>
                  <label className="block text-sm font-medium text-gray-700 mb-1">Ngày sinh *</label>
                  <input
                    type="date"
                    value={form.date_of_birth}
                    onChange={(e) => setFormOverrides((f) => ({ ...f, date_of_birth: e.target.value }))}
                    className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                  />
                </div>
                <div>
                  <label className="block text-sm font-medium text-gray-700 mb-1">Giới tính *</label>
                  <select
                    value={form.gender}
                    onChange={(e) => setFormOverrides((f) => ({ ...f, gender: e.target.value }))}
                    className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                  >
                    <option value="">Chọn giới tính</option>
                    <option value="male">Nam</option>
                    <option value="female">Nữ</option>
                    <option value="other">Khác</option>
                  </select>
                </div>
                <div className="sm:col-span-2">
                  <label className="block text-sm font-medium text-gray-700 mb-1">Địa chỉ</label>
                  <input
                    value={form.address}
                    onChange={(e) => setFormOverrides((f) => ({ ...f, address: e.target.value }))}
                    placeholder="Số nhà, đường, quận/huyện, thành phố"
                    className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                  />
                </div>
                <div>
                  <label className="block text-sm font-medium text-gray-700 mb-1">Nhóm máu</label>
                  <select
                    value={form.blood_type}
                    onChange={(e) => setFormOverrides((f) => ({ ...f, blood_type: e.target.value }))}
                    className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                  >
                    <option value="">-- Chưa biết --</option>
                    {["A", "B", "AB", "O"].includes(form.blood_type) && (
                      <option key={`legacy-${form.blood_type}`} value={form.blood_type}>
                        {form.blood_type} (định dạng cũ)
                      </option>
                    )}
                    {["A+", "A-", "B+", "B-", "AB+", "AB-", "O+", "O-"].map((bloodType) => (
                      <option key={bloodType} value={bloodType}>{bloodType}</option>
                    ))}
                  </select>
                </div>
                <div>
                  <label className="block text-sm font-medium text-gray-700 mb-1">Tiền sử dị ứng</label>
                  <input
                    value={form.allergies}
                    onChange={(e) => setFormOverrides((f) => ({ ...f, allergies: e.target.value }))}
                    placeholder="VD: Penicillin, không có"
                    className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                  />
                </div>
                <div className="sm:col-span-2">
                  <label className="block text-sm font-medium text-gray-700 mb-1">Triệu chứng / Lý do khám *</label>
                  <textarea
                    rows={3}
                    value={form.symptom}
                    onChange={(e) => setFormOverrides((f) => ({ ...f, symptom: e.target.value }))}
                    placeholder="Mô tả chi tiết triệu chứng, thời gian xuất hiện, mức độ..."
                    className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                  />
                </div>
                <div className="sm:col-span-2">
                  <label className="block text-sm font-medium text-gray-700 mb-1">Ghi chú thêm</label>
                  <textarea
                    rows={2}
                    value={form.note}
                    onChange={(e) => setFormOverrides((f) => ({ ...f, note: e.target.value }))}
                    placeholder="VD: Đi cùng người thân, cần xe lăn..."
                    className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm"
                  />
                </div>
              </div>
            </div>
          )}

          {/* ---- STEP 5: Xác nhận ---- */}
          {step === 5 && !bookedAppointmentId && (
            <div>
              <h2 className="font-display text-2xl font-medium text-gray-900">Xác nhận lịch hẹn</h2>
              <p className="text-sm text-gray-500 mt-1">Kiểm tra kỹ trước khi hoàn tất đặt lịch</p>

              <div className="mt-5 bg-darkbg rounded-2xl p-5 flex items-center gap-4">
                <div className="w-14 h-14 rounded-full bg-white/10 flex items-center justify-center text-white shrink-0">
                  <UserIcon className="w-6 h-6" />
                </div>
                <div>
                  <p className="font-semibold text-white">{selectedDoctor?.doctor_profile?.display_name}</p>
                  <p className="text-xs text-gray-400">{selectedSpecialty?.name}</p>
                  <p className="text-xs text-gray-400 flex items-center gap-3 mt-1">
                    <span className="flex items-center gap-1">
                      <CalendarDays className="w-3.5 h-3.5" />
                      {selectedSlot && format(new Date(selectedSlot), "dd/MM/yyyy")}
                    </span>
                    <span className="flex items-center gap-1">
                      <Clock className="w-3.5 h-3.5" />
                      {selectedSlot && format(new Date(selectedSlot), "HH:mm")}
                    </span>
                  </p>
                </div>
              </div>

              <div className="mt-5 divide-y divide-gray-100 border border-gray-100 rounded-2xl overflow-hidden text-sm">
                {[
                  ["Chuyên khoa", selectedSpecialty?.name],
                  ["Loại khám", APPOINTMENT_TYPES.find((type) => type.key === appointmentType)?.label],
                  ["Bác sĩ", selectedDoctor?.doctor_profile?.display_name],
                  ["Phí khám", `${selectedDoctor?.doctor_profile?.consultation_fee?.toLocaleString("vi-VN")}đ`],
                  ["Bệnh nhân", form.full_name],
                  ["Điện thoại", form.phone],
                  ["Triệu chứng", form.symptom],
                ].map(([label, value]) => (
                  <div key={label} className="flex justify-between px-4 py-3">
                    <span className="text-gray-400 text-xs uppercase tracking-wide">{label}</span>
                    <span className="text-gray-900 font-medium text-right">{value}</span>
                  </div>
                ))}
              </div>

              <p className="flex items-center gap-1.5 text-xs text-success bg-success/10 rounded-lg px-3 py-2.5 mt-5">
                <ShieldCheck className="w-3.5 h-3.5" /> Miễn phí đặt lịch · Xác nhận SMS trong 15 phút · Hủy miễn phí trước 24 giờ · Thanh toán tại phòng khám
              </p>
            </div>
          )}

          {/* ---- Kết quả sau khi đặt thành công ---- */}
          {step === 5 && bookedAppointmentId && (
            <div className="text-center py-10">
              <CheckCircle2 className="w-14 h-14 text-success mx-auto mb-4" />
              <h2 className="font-display text-2xl font-medium text-gray-900 mb-2">Đặt lịch thành công!</h2>
              <p className="text-gray-500 mb-6">
                Mã lịch hẹn #{bookedAppointmentId} {bookingNeedsApproval
                  ? "đang chờ phòng khám xác nhận."
                  : "đã được xác nhận."}
              </p>
              {bookingWarning && <p role="status" className="mx-auto mb-5 max-w-xl text-sm text-amber-700">{bookingWarning}</p>}
              <button
                onClick={() => navigate("/")}
                className="bg-primary text-white px-5 py-2.5 rounded-lg text-sm font-medium"
              >
                Về trang chủ xem lịch khám
              </button>
            </div>
          )}

          {/* Nút điều hướng */}
          {!(step === 5 && bookedAppointmentId) && (
            <div className="mt-8 flex items-center gap-3">
              {step > 1 && (
                <button
                  onClick={goBack}
                  className="flex items-center gap-1 px-5 py-2.5 rounded-lg border border-gray-200 text-sm font-medium text-gray-600 hover:bg-gray-50"
                >
                  <ChevronLeft className="w-4 h-4" /> Quay lại
                </button>
              )}
              {step < 5 && (
                <button
                  onClick={goNext}
                  disabled={!canProceed || holdMutation.isPending}
                  className="flex-1 flex items-center justify-center gap-1 px-5 py-2.5 rounded-lg bg-primary text-white text-sm font-medium disabled:opacity-40 disabled:cursor-not-allowed"
                >
                  {holdMutation.isPending ? <><Loader2 className="w-4 h-4 animate-spin" /> Đang giữ chỗ</> : <>Tiếp theo <ChevronRight className="w-4 h-4" /></>}
                </button>
              )}
              {step === 5 && (
                <button
                  onClick={() => bookMutation.mutate()}
                  disabled={bookMutation.isPending}
                  className="flex-1 flex items-center justify-center gap-2 px-5 py-2.5 rounded-lg bg-primary text-white text-sm font-medium disabled:opacity-60"
                >
                  {bookMutation.isPending ? <Loader2 className="w-4 h-4 animate-spin" /> : <Check className="w-4 h-4" />}
                  Xác nhận đặt lịch
                </button>
              )}
            </div>
          )}
        </div>

        {/* Sidebar tóm tắt */}
        <div className="lg:sticky lg:top-6 bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
          <div className="bg-darkbg px-5 py-4">
            <p className="text-[10px] tracking-widest text-gray-400 uppercase">Lịch hẹn của bạn</p>
            <p className="font-display text-lg font-medium text-white">Phòng Khám Master</p>
          </div>
          <div className="p-5 space-y-4">
            {!selectedSpecialty && !selectedDoctor && !selectedSlot && (
              <div className="text-center py-6">
                <FileText className="w-8 h-8 text-gray-300 mx-auto mb-2" />
                <p className="text-xs text-gray-400">Thông tin lịch hẹn sẽ xuất hiện khi bạn điền từng bước</p>
              </div>
            )}

            {selectedSpecialty && (
              <div>
                <div className="flex items-center justify-between mb-1">
                  <p className="text-[10px] tracking-widest text-gray-400 uppercase">Chuyên khoa</p>
                  <button onClick={() => setStep(1)} className="text-xs text-primary font-medium">Sửa</button>
                </div>
                <p className="text-sm font-medium text-gray-900">{selectedSpecialty.name}</p>
              </div>
            )}

            {selectedSpecialty && (
              <div className="pt-3 border-t border-gray-100">
                <div className="flex items-center justify-between mb-1">
                  <p className="text-[10px] tracking-widest text-gray-400 uppercase">Loại khám</p>
                  <button onClick={() => setStep(1)} className="text-xs text-primary font-medium">Sửa</button>
                </div>
                <p className="text-sm font-medium text-gray-900">
                  {APPOINTMENT_TYPES.find((type) => type.key === appointmentType)?.label} ·{" "}
                  {APPOINTMENT_TYPES.find((type) => type.key === appointmentType)?.duration} phút
                </p>
              </div>
            )}

            {selectedDoctor && (
              <div className="pt-3 border-t border-gray-100">
                <div className="flex items-center justify-between mb-1">
                  <p className="text-[10px] tracking-widest text-gray-400 uppercase">Bác sĩ</p>
                  <button onClick={() => setStep(2)} className="text-xs text-primary font-medium">Sửa</button>
                </div>
                <div className="flex items-center gap-2">
                  <div className="w-8 h-8 rounded-full bg-gray-100 flex items-center justify-center text-gray-400 shrink-0">
                    <UserIcon className="w-4 h-4" />
                  </div>
                  <div>
                    <p className="text-sm font-medium text-gray-900">{selectedDoctor.doctor_profile?.display_name}</p>
                    <p className="text-xs text-success">
                      {selectedDoctor.doctor_profile?.consultation_fee?.toLocaleString("vi-VN")}đ
                    </p>
                  </div>
                </div>
              </div>
            )}

            {selectedSlot && (
              <div className="pt-3 border-t border-gray-100">
                <div className="flex items-center justify-between mb-1">
                  <p className="text-[10px] tracking-widest text-gray-400 uppercase">Ngày &amp; giờ</p>
                  <button onClick={() => setStep(3)} className="text-xs text-primary font-medium">Sửa</button>
                </div>
                <p className="text-sm font-medium text-gray-900">
                  {format(new Date(selectedSlot), "EEEE, dd/MM/yyyy", { locale: vi })}
                </p>
                <p className="text-sm font-semibold text-primary">{format(new Date(selectedSlot), "HH:mm")}</p>
              </div>
            )}

            {(selectedSpecialty || selectedDoctor) && (
              <p className="flex items-center gap-1.5 text-xs text-success bg-success/10 rounded-lg px-3 py-2 mt-2">
                <ShieldCheck className="w-3.5 h-3.5" /> Miễn phí · Hủy trước 24h · Xác nhận SMS
              </p>
            )}
          </div>
        </div>
      </div>
    </div>
  );
}