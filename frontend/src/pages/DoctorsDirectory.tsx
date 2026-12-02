import { useState, useMemo } from "react";
import { useQuery } from "@tanstack/react-query";
import { useNavigate } from "react-router-dom";
import {
  Search, Star, MapPin, Users, Award, MessageSquare, X, Grid3x3, List,
  HeartPulse, Brain, Bone, Smile, Baby, ChevronDown, CalendarDays, Phone,
} from "lucide-react";
import { api } from "../services/api";
import { useAuth } from "../hooks/authContext";
import PublicNavbar from "../components/PublicNavbar";
import PublicFooter from "../components/PublicFooter";
import type { Specialty, Doctor, IconComponent } from "../types";

/**
 * Trang danh sách + hồ sơ bác sĩ. Toàn bộ số liệu (kinh nghiệm, bệnh viện,
 * nhãn chuyên môn, đánh giá, số bệnh nhân, lịch làm việc, có lịch hôm nay)
 * đều lấy thật từ database. Vài mục trong bản thiết kế gốc (số "Công trình",
 * "Thành tích & Giải thưởng", "Ngôn ngữ") database chưa có cột tương ứng
 * nên đã bỏ thay vì hiển thị giả.
 */

const SPECIALTY_ICON: Record<string, { icon: IconComponent; bg: string; fg: string }> = {
  "noi-tong-quat": { icon: HeartPulse, bg: "bg-blue-50", fg: "text-blue-500" },
  "nhi-khoa": { icon: Baby, bg: "bg-emerald-50", fg: "text-emerald-500" },
  "san-phu-khoa": { icon: HeartPulse, bg: "bg-pink-50", fg: "text-pink-500" },
  "da-lieu": { icon: Smile, bg: "bg-amber-50", fg: "text-amber-500" },
  "tai-mui-hong": { icon: Brain, bg: "bg-violet-50", fg: "text-violet-500" },
  "rang-ham-mat": { icon: Bone, bg: "bg-cyan-50", fg: "text-cyan-500" },
};

const WEEKDAY_LABEL = ["CN", "T2", "T3", "T4", "T5", "T6", "T7"];

type SortKey = "rating" | "experience" | "fee_asc" | "fee_desc";

function normalizeSearchText(value: string): string {
  return value
    .normalize("NFD")
    .replace(/[\u0300-\u036f]/g, "")
    .toLocaleLowerCase("vi")
    .replace(/đ/g, "d");
}

export default function DoctorsDirectory() {
  const navigate = useNavigate();
  const { user } = useAuth();

  const [search, setSearch] = useState("");
  const [specialtyId, setSpecialtyId] = useState<number | null>(null);
  const [todayOnly, setTodayOnly] = useState(false);
  const [sort, setSort] = useState<SortKey>("rating");
  const [view, setView] = useState<"grid" | "list">("grid");
  const [detailDoctorId, setDetailDoctorId] = useState<number | null>(null);

  const { data: specialties } = useQuery({
    queryKey: ["specialties"],
    queryFn: async () => (await api.get<{ specialties: Specialty[] }>("/specialties")).data.specialties,
  });

  const { data: doctors, isLoading } = useQuery({
    queryKey: ["doctors", "directory", specialtyId],
    queryFn: async () =>
      (await api.get<{ doctors: Doctor[] }>("/doctors", { params: { specialty_id: specialtyId } })).data.doctors,
  });

  const { data: detailDoctor } = useQuery({
    queryKey: ["doctors", "detail", detailDoctorId],
    queryFn: async () => (await api.get<{ doctor: Doctor }>(`/doctors/${detailDoctorId}`)).data.doctor,
    enabled: !!detailDoctorId,
  });

  const filteredDoctors = useMemo(() => {
    let list = doctors ?? [];

    if (search.trim()) {
      const terms = normalizeSearchText(search).split(/\s+/).filter(Boolean);
      list = list.filter(
        (d) => {
          const searchableText = normalizeSearchText([
            d.doctor_profile?.display_name,
            d.specialty?.name,
            d.specialty?.slug,
            d.doctor_profile?.specialty_tags,
            d.doctor_profile?.hospital_name,
            ...(d.doctor_qualifications ?? []).flatMap((qualification) => [
              qualification.qualification_type,
              qualification.title,
              qualification.institution,
            ]),
            ...(d.doctor_experiences ?? []).flatMap((experience) => [
              experience.organization,
              experience.position,
            ]),
          ].filter(Boolean).join(" "));

          return terms.some((term) => searchableText.includes(term));
        }
      );
    }

    if (todayOnly) {
      list = list.filter((d) => d.has_slot_today);
    }

    const sorted = [...list];
    switch (sort) {
      case "rating":
        sorted.sort((a, b) => (b.rating_average ?? 0) - (a.rating_average ?? 0));
        break;
      case "experience":
        sorted.sort((a, b) => (b.doctor_profile?.years_of_experience ?? 0) - (a.doctor_profile?.years_of_experience ?? 0));
        break;
      case "fee_asc":
        sorted.sort((a, b) => (a.doctor_profile?.consultation_fee ?? 0) - (b.doctor_profile?.consultation_fee ?? 0));
        break;
      case "fee_desc":
        sorted.sort((a, b) => (b.doctor_profile?.consultation_fee ?? 0) - (a.doctor_profile?.consultation_fee ?? 0));
        break;
    }
    return sorted;
  }, [doctors, search, todayOnly, sort]);

  const avgRating = useMemo(() => {
    const rated = (doctors ?? []).filter((d) => typeof d.rating_average === "number");
    if (!rated.length) return null;
    return (rated.reduce((sum, d) => sum + (d.rating_average ?? 0), 0) / rated.length).toFixed(1);
  }, [doctors]);

  function goToBooking(doctorId?: number) {
    if (user?.role === "patient") {
      navigate(doctorId ? `/patient/book?doctor=${doctorId}` : "/patient/book");
    } else {
      navigate("/login");
    }
  }

  return (
    <div className="bg-gray-50 min-h-screen">
      <PublicNavbar />

      {/* Hero */}
      <section className="bg-darkbg py-12">
        <div className="max-w-6xl mx-auto px-4 lg:px-8 text-center">
          <span className="inline-flex items-center gap-2 text-xs font-medium tracking-wide text-blue-300 bg-blue-500/10 border border-blue-400/20 rounded-full px-3 py-1.5">
            <span className="w-1.5 h-1.5 rounded-full bg-blue-400" /> ĐỘI NGŨ CHUYÊN GIA
          </span>
          <h1 className="mt-4 font-display text-3xl sm:text-4xl font-medium text-white">
            Gặp gỡ các bác sĩ <span className="text-primary">chuyên khoa</span>
          </h1>
          <p className="mt-2 text-sm text-gray-400 max-w-xl mx-auto">
            Đội ngũ bác sĩ chuyên khoa giàu kinh nghiệm, tận tâm chăm sóc sức khỏe của bạn
          </p>

          <div className="mt-6 max-w-xl mx-auto flex items-center gap-2 bg-white rounded-xl p-1.5 shadow-lg">
            <Search className="w-4 h-4 text-gray-400 ml-2 shrink-0" />
            <input
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              aria-label="Tìm bác sĩ theo tên, chuyên khoa hoặc chuyên môn"
              placeholder="Tìm bác sĩ, chuyên khoa, chuyên môn..."
              className="flex-1 text-sm text-gray-700 placeholder:text-gray-400 outline-none bg-transparent py-2"
            />
            {search && (
              <button
                type="button"
                onClick={() => setSearch("")}
                aria-label="Xóa nội dung tìm kiếm"
                className="p-2 text-gray-400 hover:text-gray-700"
              >
                <X className="w-4 h-4" />
              </button>
            )}
          </div>

          <div className="mt-8 flex items-center justify-center gap-8 flex-wrap">
            {[
              [`${doctors?.length ?? 0}+`, "Bác sĩ chuyên khoa"],
              [`${specialties?.length ?? 0}`, "Chuyên khoa"],
              [avgRating ? `${avgRating}★` : "—", "Đánh giá trung bình"],
            ].map(([n, l]) => (
              <div key={l}>
                <p className="text-2xl font-semibold text-primary">{n}</p>
                <p className="text-xs text-gray-500">{l}</p>
              </div>
            ))}
          </div>
        </div>
      </section>

      <div className="max-w-6xl mx-auto px-4 lg:px-8 py-6">
        {/* Filter pills */}
        <div className="flex items-center gap-2 overflow-x-auto pb-2">
          <button
            onClick={() => setSpecialtyId(null)}
            className={`shrink-0 text-sm font-medium px-4 py-2 rounded-full border ${
              specialtyId === null ? "border-primary text-primary bg-primary/5" : "border-gray-200 text-gray-600"
            }`}
          >
            Tất cả
          </button>
          {specialties?.map((s) => {
            const meta = SPECIALTY_ICON[s.slug] ?? { icon: HeartPulse, bg: "", fg: "" };
            const Icon = meta.icon;
            return (
              <button
                key={s.id}
                onClick={() => setSpecialtyId(s.id)}
                className={`shrink-0 flex items-center gap-1.5 text-sm font-medium px-4 py-2 rounded-full border ${
                  specialtyId === s.id ? "border-primary text-primary bg-primary/5" : "border-gray-200 text-gray-600"
                }`}
              >
                <Icon className="w-3.5 h-3.5" /> {s.name}
              </button>
            );
          })}
        </div>

        {/* Toolbar */}
        <div className="mt-4 flex items-center flex-wrap gap-3">
          <span className="text-sm font-medium text-gray-700">{filteredDoctors.length} bác sĩ</span>
          <button
            onClick={() => setTodayOnly(!todayOnly)}
            className={`flex items-center gap-1.5 text-xs font-medium px-3 py-1.5 rounded-full border ${
              todayOnly ? "border-success text-success bg-success/10" : "border-gray-200 text-gray-500"
            }`}
          >
            <span className={`w-1.5 h-1.5 rounded-full ${todayOnly ? "bg-success" : "bg-gray-300"}`} /> Có lịch hôm nay
          </button>

          <div className="ml-auto flex items-center gap-2">
            <div className="relative">
              <select
                value={sort}
                onChange={(e) => setSort(e.target.value as SortKey)}
                className="appearance-none text-sm border border-gray-200 rounded-lg pl-3 pr-8 py-2 bg-white text-gray-700"
              >
                <option value="rating">Đánh giá cao nhất</option>
                <option value="experience">Kinh nghiệm nhiều nhất</option>
                <option value="fee_asc">Giá thấp nhất</option>
                <option value="fee_desc">Giá cao nhất</option>
              </select>
              <ChevronDown className="w-3.5 h-3.5 text-gray-400 absolute right-2.5 top-1/2 -translate-y-1/2 pointer-events-none" />
            </div>
            <div className="flex border border-gray-200 rounded-lg overflow-hidden">
              <button
                onClick={() => setView("grid")}
                className={`p-2 ${view === "grid" ? "bg-primary text-white" : "bg-white text-gray-400"}`}
              >
                <Grid3x3 className="w-4 h-4" />
              </button>
              <button
                onClick={() => setView("list")}
                className={`p-2 ${view === "list" ? "bg-primary text-white" : "bg-white text-gray-400"}`}
              >
                <List className="w-4 h-4" />
              </button>
            </div>
          </div>
        </div>

        {/* Doctor list */}
        {isLoading && (
          <div className="mt-6 grid sm:grid-cols-2 lg:grid-cols-3 gap-5">
            {[1, 2, 3].map((i) => (
              <div key={i} className="skeleton h-72 w-full rounded-2xl" />
            ))}
          </div>
        )}

        {!isLoading && filteredDoctors.length === 0 && (
          <p className="text-center text-gray-400 py-16">Không tìm thấy bác sĩ phù hợp.</p>
        )}

        {view === "grid" ? (
          <div className="mt-6 grid sm:grid-cols-2 lg:grid-cols-3 gap-5">
            {filteredDoctors.map((d) => (
              <DoctorCard key={d.id} doctor={d} onView={() => setDetailDoctorId(d.id)} onBook={() => goToBooking(d.id)} />
            ))}
          </div>
        ) : (
          <div className="mt-6 space-y-3">
            {filteredDoctors.map((d) => (
              <DoctorRow key={d.id} doctor={d} onView={() => setDetailDoctorId(d.id)} onBook={() => goToBooking(d.id)} />
            ))}
          </div>
        )}
      </div>

      <PublicFooter />

      {/* Detail slide-over */}
      {detailDoctorId && (
        <div className="fixed inset-0 z-50 flex justify-end">
          <div className="absolute inset-0 bg-black/40" onClick={() => setDetailDoctorId(null)} />
          <div className="relative w-full max-w-md bg-white h-full overflow-y-auto shadow-2xl">
            <button
              onClick={() => setDetailDoctorId(null)}
              className="absolute top-3 right-3 z-10 w-9 h-9 rounded-full bg-white/90 flex items-center justify-center shadow"
            >
              <X className="w-4 h-4" />
            </button>

            {detailDoctor ? (
              <DoctorDetailPanel doctor={detailDoctor} onBook={() => goToBooking(detailDoctor.id)} />
            ) : (
              <div className="p-6 space-y-3">
                <div className="skeleton h-48 w-full" />
                <div className="skeleton h-6 w-2/3" />
                <div className="skeleton h-4 w-1/2" />
              </div>
            )}
          </div>
        </div>
      )}
    </div>
  );
}

function DoctorTags({ tags }: { tags?: string }) {
  if (!tags) return null;
  const list = tags.split(",").map((t) => t.trim()).filter(Boolean);
  const shown = list.slice(0, 3);
  const extra = list.length - shown.length;
  return (
    <div className="flex flex-wrap gap-1.5 mt-2">
      {shown.map((t) => (
        <span key={t} className="text-[11px] px-2 py-0.5 rounded-full bg-primary/5 text-primary border border-primary/10">
          {t}
        </span>
      ))}
      {extra > 0 && <span className="text-[11px] px-2 py-0.5 text-gray-400">+{extra}</span>}
    </div>
  );
}

function AvailabilityBadge({ hasToday }: { hasToday?: boolean }) {
  return (
    <span
      className={`text-[11px] font-medium px-2.5 py-1 rounded-full flex items-center gap-1 ${
        hasToday ? "bg-success/90 text-white" : "bg-white/90 text-gray-600"
      }`}
    >
      <span className={`w-1.5 h-1.5 rounded-full ${hasToday ? "bg-white" : "bg-gray-400"}`} />
      {hasToday ? "Hôm nay" : "Xem lịch"}
    </span>
  );
}

function DoctorCard({ doctor: d, onView, onBook }: { doctor: Doctor; onView: () => void; onBook: () => void }) {
  const meta = SPECIALTY_ICON[d.specialty?.slug ?? ""] ?? { icon: HeartPulse, bg: "bg-blue-50", fg: "text-blue-500" };
  const Icon = meta.icon;
  return (
    <div className="bg-white rounded-2xl border border-gray-100 overflow-hidden hover:shadow-lg transition-shadow">
      <div className="relative h-40 bg-gradient-to-br from-gray-100 to-gray-50 flex items-center justify-center text-gray-300">
        <Icon className="w-12 h-12" />
        <span className={`absolute top-3 left-3 text-[11px] font-medium px-2.5 py-1 rounded-full ${meta.bg} ${meta.fg}`}>
          {d.specialty?.name}
        </span>
        <span className="absolute top-3 right-3">
          <AvailabilityBadge hasToday={d.has_slot_today} />
        </span>
      </div>
      <div className="p-4">
        <p className="font-semibold text-gray-900">{d.doctor_profile?.display_name}</p>
        <p className="text-xs text-gray-500">
          {d.specialty?.name} · {d.doctor_profile?.years_of_experience} năm KN
        </p>
        {d.doctor_profile?.hospital_name && (
          <p className="flex items-center gap-1 text-xs text-gray-400 mt-1">
            <MapPin className="w-3 h-3" /> {d.doctor_profile.hospital_name}
          </p>
        )}
        <DoctorTags tags={d.doctor_profile?.specialty_tags} />

        {typeof d.rating_average === "number" && (
          <p className="flex items-center gap-1 text-sm text-amber-500 mt-2.5">
            <Star className="w-4 h-4 fill-current" />
            <span className="font-medium text-gray-800">{d.rating_average}</span>
            <span className="text-gray-400 text-xs">({d.rating_count})</span>
          </p>
        )}

        <div className="mt-3 pt-3 border-t border-gray-100 flex items-center justify-between">
          <div>
            <p className="text-[10px] text-gray-400 uppercase tracking-wide">Phí khám</p>
            <p className="font-semibold text-gray-900 text-sm">
              {d.doctor_profile?.consultation_fee?.toLocaleString("vi-VN")}đ
            </p>
          </div>
          <div className="flex gap-2">
            <button onClick={onView} className="text-xs font-medium px-3 py-1.5 rounded-lg border border-gray-200 text-gray-600">
              Xem hồ sơ
            </button>
            <button onClick={onBook} className="text-xs font-medium px-3 py-1.5 rounded-lg bg-primary text-white">
              Đặt lịch
            </button>
          </div>
        </div>
      </div>
    </div>
  );
}

function DoctorRow({ doctor: d, onView, onBook }: { doctor: Doctor; onView: () => void; onBook: () => void }) {
  const meta = SPECIALTY_ICON[d.specialty?.slug ?? ""] ?? { icon: HeartPulse, bg: "bg-blue-50", fg: "text-blue-500" };
  const Icon = meta.icon;
  return (
    <div className="bg-white rounded-2xl border border-gray-100 p-4 flex items-center gap-4 hover:shadow-md transition-shadow">
      <div className="w-16 h-16 rounded-xl bg-gradient-to-br from-gray-100 to-gray-50 flex items-center justify-center text-gray-300 shrink-0">
        <Icon className="w-7 h-7" />
      </div>
      <div className="flex-1 min-w-0">
        <div className="flex items-center gap-2 flex-wrap">
          <p className="font-semibold text-gray-900">{d.doctor_profile?.display_name}</p>
          <span className={`text-[11px] font-medium px-2 py-0.5 rounded-full ${meta.bg} ${meta.fg}`}>{d.specialty?.name}</span>
        </div>
        <p className="text-xs text-gray-500 flex items-center gap-1 mt-0.5">
          <MapPin className="w-3 h-3" /> {d.doctor_profile?.hospital_name} · {d.doctor_profile?.years_of_experience} năm KN
        </p>
        <DoctorTags tags={d.doctor_profile?.specialty_tags} />
      </div>
      <div className="text-right shrink-0 hidden sm:block">
        {typeof d.rating_average === "number" && (
          <p className="flex items-center justify-end gap-1 text-sm text-amber-500">
            <Star className="w-4 h-4 fill-current" />
            <span className="font-medium text-gray-800">{d.rating_average}</span>
          </p>
        )}
        <p className="font-semibold text-gray-900 text-sm mt-1">
          {d.doctor_profile?.consultation_fee?.toLocaleString("vi-VN")}đ
        </p>
      </div>
      <div className="flex gap-2 shrink-0">
        <button onClick={onView} className="text-xs font-medium px-3 py-1.5 rounded-lg border border-gray-200 text-gray-600">
          Xem hồ sơ
        </button>
        <button onClick={onBook} className="text-xs font-medium px-3 py-1.5 rounded-lg bg-primary text-white">
          Đặt lịch
        </button>
      </div>
    </div>
  );
}

function DoctorDetailPanel({ doctor: d, onBook }: { doctor: Doctor; onBook: () => void }) {
  const meta = SPECIALTY_ICON[d.specialty?.slug ?? ""] ?? { icon: HeartPulse, bg: "bg-blue-50", fg: "text-blue-500" };
  const Icon = meta.icon;

  const scheduleGroups = useMemo(() => {
    const groups = new Map<string, string>();
    (d.doctor_schedules ?? []).forEach((s) => {
      const key = `${s.start_time.slice(0, 5)}-${s.end_time.slice(0, 5)}`;
      const day = WEEKDAY_LABEL[s.day_of_week];
      groups.set(key, groups.has(key) ? `${groups.get(key)}-${day}` : day);
    });
    return Array.from(groups.entries()).map(([time, days]) => ({ time, days }));
  }, [d.doctor_schedules]);

  return (
    <div>
      <div className={`h-48 bg-gradient-to-br ${meta.bg} flex items-center justify-center text-gray-300 relative`}>
        <Icon className={`w-16 h-16 ${meta.fg} opacity-60`} />
        <div className="absolute bottom-0 left-0 right-0 bg-gradient-to-t from-black/70 to-transparent p-4">
          <span className="text-[11px] font-medium px-2.5 py-1 rounded-full bg-white/90 text-gray-800">{d.specialty?.name}</span>
          <p className="font-display text-xl font-medium text-white mt-1.5">{d.doctor_profile?.display_name}</p>
          <div className="flex items-center gap-2 mt-1">
            {typeof d.rating_average === "number" && (
              <span className="flex items-center gap-1 text-sm text-amber-300">
                <Star className="w-4 h-4 fill-current" /> {d.rating_average} ({d.rating_count} đánh giá)
              </span>
            )}
            {d.has_slot_today && (
              <span className="text-xs text-success bg-white/90 rounded-full px-2 py-0.5 flex items-center gap-1">
                <span className="w-1.5 h-1.5 rounded-full bg-success" /> Có lịch hôm nay
              </span>
            )}
          </div>
        </div>
      </div>

      <div className="grid grid-cols-3 divide-x divide-gray-100 border-b border-gray-100">
        {[
          { icon: Users, value: d.patient_count ?? 0, label: "Bệnh nhân" },
          { icon: Award, value: `${d.doctor_profile?.years_of_experience ?? 0} năm`, label: "Kinh nghiệm" },
          { icon: MessageSquare, value: d.rating_count ?? 0, label: "Lượt đánh giá" },
        ].map(({ icon: StatIcon, value, label }) => (
          <div key={label} className="text-center py-4">
            <StatIcon className="w-4 h-4 text-gray-400 mx-auto mb-1" />
            <p className="font-semibold text-gray-900">{value}</p>
            <p className="text-[11px] text-gray-400">{label}</p>
          </div>
        ))}
      </div>

      <div className="p-5 space-y-5">
        {d.doctor_profile?.biography && (
          <div>
            <p className="font-semibold text-gray-900 mb-1.5">Giới thiệu</p>
            <p className="text-sm text-gray-600 leading-relaxed">{d.doctor_profile.biography}</p>
          </div>
        )}

        {d.doctor_qualifications && d.doctor_qualifications.length > 0 && (
          <div>
            <p className="text-[11px] text-gray-400 uppercase tracking-wide mb-1">Bằng cấp</p>
            {d.doctor_qualifications.map((q) => (
              <p key={q.id} className="text-sm font-medium text-gray-800">
                {q.title} {q.institution ? `· ${q.institution}` : ""}
              </p>
            ))}
          </div>
        )}

        {d.doctor_profile?.hospital_name && (
          <div className="flex items-start gap-2">
            <MapPin className="w-4 h-4 text-gray-400 mt-0.5" />
            <div>
              <p className="text-[11px] text-gray-400 uppercase tracking-wide">Cơ sở khám</p>
              <p className="text-sm font-medium text-gray-800">{d.doctor_profile.hospital_name}</p>
            </div>
          </div>
        )}

        {d.doctor_profile?.specialty_tags && (
          <div>
            <p className="font-semibold text-gray-900 mb-2">Chuyên môn</p>
            <div className="flex flex-wrap gap-1.5">
              {d.doctor_profile.specialty_tags.split(",").map((t) => (
                <span key={t} className="text-xs px-2.5 py-1 rounded-full bg-primary/5 text-primary border border-primary/10">
                  {t.trim()}
                </span>
              ))}
            </div>
          </div>
        )}

        {scheduleGroups.length > 0 && (
          <div>
            <p className="font-semibold text-gray-900 mb-2">Lịch khám</p>
            <div className="space-y-2">
              {scheduleGroups.map((g) => (
                <div key={g.time} className="flex items-center justify-between text-sm border border-gray-100 rounded-lg px-3 py-2.5">
                  <span className="flex items-center gap-2 text-gray-700">
                    <CalendarDays className="w-4 h-4 text-primary" /> Thứ {g.days}
                  </span>
                  <span className="text-primary font-medium">{g.time}</span>
                </div>
              ))}
            </div>
          </div>
        )}

        <div className="bg-gray-50 rounded-xl p-4">
          <p className="text-[11px] text-gray-400 uppercase tracking-wide mb-2">Thông tin liên hệ</p>
          <p className="flex items-center gap-2 text-sm text-gray-700 mb-1">
            <MapPin className="w-3.5 h-3.5" /> 123 Nguyễn Huệ, Quận 1, TP.HCM
          </p>
          <p className="flex items-center gap-2 text-sm text-gray-700">
            <Phone className="w-3.5 h-3.5" /> 1900 123 456
          </p>
        </div>
      </div>

      <div className="sticky bottom-0 bg-white border-t border-gray-100 p-4 flex items-center justify-between gap-3">
        <div>
          <p className="text-[10px] text-gray-400 uppercase tracking-wide">Phí khám</p>
          <p className="font-semibold text-danger text-lg">{d.doctor_profile?.consultation_fee?.toLocaleString("vi-VN")}đ</p>
        </div>
        <button onClick={onBook} className="flex-1 flex items-center justify-center gap-2 bg-primary text-white font-medium rounded-lg py-3 text-sm">
          <CalendarDays className="w-4 h-4" /> Đặt lịch khám
        </button>
      </div>
    </div>
  );
}