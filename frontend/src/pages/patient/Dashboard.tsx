import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { useNavigate } from "react-router-dom";
import { format, addDays } from "date-fns";
import {
  Search, ShieldCheck, Star, Clock, ArrowRight,
  HeartPulse, Brain, Bone, Smile, Baby,
} from "lucide-react";
import { api } from "../../services/api";
import { useAuth } from "../../hooks/useAuth";
import PublicNavbar from "../../components/PublicNavbar";
import PublicFooter from "../../components/PublicFooter";
import PatientAppointmentsSection from "../../components/PatientAppointmentsSection";
import ChatWidget from "../../components/ChatWidget";
import type { Specialty, Doctor } from "../../types";

const SPECIALTY_ICON: Record<string, { icon: any; bg: string; fg: string }> = {
  "noi-tong-quat": { icon: HeartPulse, bg: "bg-blue-50", fg: "text-blue-500" },
  "nhi-khoa": { icon: Baby, bg: "bg-emerald-50", fg: "text-emerald-500" },
  "san-phu-khoa": { icon: HeartPulse, bg: "bg-pink-50", fg: "text-pink-500" },
  "da-lieu": { icon: Smile, bg: "bg-amber-50", fg: "text-amber-500" },
  "tai-mui-hong": { icon: Brain, bg: "bg-violet-50", fg: "text-violet-500" },
  "rang-ham-mat": { icon: Bone, bg: "bg-cyan-50", fg: "text-cyan-500" },
};

const PROCESS_STEPS = [
  { n: "01", title: "Chọn chuyên khoa", desc: "Chọn chuyên khoa phù hợp với tình trạng sức khỏe của bạn, hoặc để trợ lý AI gợi ý giúp." },
  { n: "02", title: "Chọn bác sĩ & khung giờ", desc: "Xem hồ sơ, kinh nghiệm của bác sĩ và chọn khung giờ còn trống phù hợp với bạn." },
  { n: "03", title: "Điền thông tin khám", desc: "Mô tả triệu chứng để bác sĩ chuẩn bị trước, giúp buổi khám hiệu quả hơn." },
  { n: "04", title: "Xác nhận & nhắc lịch", desc: "Nhận xác nhận qua email/SMS và nhắc nhở tự động trước giờ hẹn." },
];

const TESTIMONIALS = [
  { initials: "TH", color: "bg-blue-500", name: "Nguyễn Thu Hương", date: "Tháng 7, 2026", text: "Đặt lịch rất nhanh và tiện lợi. Bác sĩ tận tâm, giải thích rõ ràng từng bước điều trị. Tôi sẽ tiếp tục dùng dịch vụ này." },
  { initials: "VP", color: "bg-rose-500", name: "Lê Văn Phúc", date: "Tháng 7, 2026", text: "Trước đây tôi thường phải chờ 2-3 tiếng ở bệnh viện. Giờ đặt lịch trực tuyến chỉ mất 5 phút và đúng giờ hẹn. Tuyệt vời!" },
  { initials: "MC", color: "bg-sky-500", name: "Trần Minh Châu", date: "Tháng 6, 2026", text: "Giao diện dễ dùng, thông tin bác sĩ rõ ràng. Tôi đặt lịch cho ba mẹ cao tuổi rất dễ dàng dù họ không rành công nghệ." },
];

export default function HomePage() {
  const navigate = useNavigate();
  const { user } = useAuth();
  const [quickDate, setQuickDate] = useState(format(addDays(new Date(), 1), "yyyy-MM-dd"));
  const [quickSpecialty, setQuickSpecialty] = useState("");
  const [quickPhone, setQuickPhone] = useState("");

  const { data: specialties } = useQuery({
    queryKey: ["specialties"],
    queryFn: async () => (await api.get<{ specialties: Specialty[] }>("/specialties")).data.specialties,
  });

  const { data: doctors } = useQuery({
    queryKey: ["doctors", "all"],
    queryFn: async () => (await api.get<{ doctors: Doctor[] }>("/doctors")).data.doctors,
  });

  const featuredDoctors = doctors?.slice(0, 3);

  const doctorCountBySpecialty = (doctors ?? []).reduce<Record<number, number>>((acc, d) => {
    acc[d.primary_specialty_id] = (acc[d.primary_specialty_id] ?? 0) + 1;
    return acc;
  }, {});

  function handleQuickBook() {
    if (user?.role === "patient") {
      navigate(`/patient/book${quickSpecialty ? `?specialty=${quickSpecialty}` : ""}`);
    } else {
      navigate("/login");
    }
  }

  return (
    <div className="bg-white">
      <PublicNavbar />

      <section className="relative bg-darkbg overflow-hidden">
        <div
          className="absolute inset-0 opacity-[0.07]"
          style={{
            backgroundImage:
              "radial-gradient(circle at 20% 20%, white 1px, transparent 1px), radial-gradient(circle at 80% 60%, white 1px, transparent 1px)",
            backgroundSize: "48px 48px",
          }}
        />
        <div className="relative max-w-7xl mx-auto px-4 lg:px-8 py-16 lg:py-24 grid lg:grid-cols-[1.1fr_0.9fr] gap-12 items-start">
          <div>
            <span className="inline-flex items-center gap-2 text-xs font-medium tracking-wide text-blue-300 bg-blue-500/10 border border-blue-400/20 rounded-full px-3 py-1.5">
              <span className="w-1.5 h-1.5 rounded-full bg-blue-400" /> ĐẶT LỊCH KHÁM TRỰC TUYẾN
            </span>

            <h1 className="mt-5 font-display text-4xl sm:text-5xl lg:text-6xl font-medium text-white leading-[1.1]">
              Đặt lịch khám <span className="text-primary">nhanh chóng</span>,<br />
              không cần chờ đợi
            </h1>

            <p className="mt-5 text-gray-400 text-base sm:text-lg max-w-lg">
              Kết nối với đội ngũ bác sĩ chuyên khoa. Đặt lịch trong 3 phút, nhận xác nhận
              ngay qua email/SMS, và trò chuyện với trợ lý AI khi cần tư vấn nhanh.
            </p>

            <div className="mt-7 flex items-center gap-2 bg-white rounded-xl p-1.5 max-w-lg shadow-lg shadow-black/20">
              <Search className="w-4 h-4 text-gray-400 ml-2 shrink-0" />
              <input
                placeholder="Tìm chuyên khoa, bác sĩ..."
                className="flex-1 text-sm text-gray-700 placeholder:text-gray-400 outline-none bg-transparent py-2"
              />
              <button
                onClick={handleQuickBook}
                className="bg-primary hover:bg-primary/90 text-white text-sm font-medium px-4 py-2 rounded-lg shrink-0"
              >
                Tìm kiếm
              </button>
            </div>

            <div className="mt-9 flex items-center gap-8">
              {[
                ["23+", "Bệnh nhân"],
                ["5+", "Bác sĩ"],
                ["6", "Chuyên khoa"],
              ].map(([n, l]) => (
                <div key={l}>
                  <p className="text-2xl font-semibold text-white">{n}</p>
                  <p className="text-xs text-gray-500">{l}</p>
                </div>
              ))}
            </div>
          </div>

          <div className="bg-white rounded-2xl shadow-2xl shadow-black/30 p-6 lg:mt-4">
            <h3 className="font-semibold text-gray-900 mb-4">Đặt lịch nhanh</h3>
            <div className="space-y-3">
              <select
                value={quickSpecialty}
                onChange={(e) => setQuickSpecialty(e.target.value)}
                className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm text-gray-700"
              >
                <option value="">Chọn chuyên khoa</option>
                {specialties?.map((s) => (
                  <option key={s.id} value={s.id}>
                    {s.name}
                  </option>
                ))}
              </select>
              <input
                type="date"
                value={quickDate}
                min={format(new Date(), "yyyy-MM-dd")}
                onChange={(e) => setQuickDate(e.target.value)}
                className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm text-gray-700"
              />
              <input
                value={quickPhone}
                onChange={(e) => setQuickPhone(e.target.value)}
                placeholder="Số điện thoại của bạn"
                className="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm text-gray-700 placeholder:text-gray-400"
              />
              <button
                onClick={handleQuickBook}
                className="w-full bg-primary hover:bg-primary/90 text-white font-medium rounded-lg py-3 text-sm flex items-center justify-center gap-1.5"
              >
                Đặt lịch ngay <ArrowRight className="w-4 h-4" />
              </button>
              <p className="flex items-center gap-1.5 text-xs text-emerald-600 bg-emerald-50 rounded-lg px-3 py-2">
                <ShieldCheck className="w-3.5 h-3.5" /> Xác nhận qua SMS · Có thể hủy miễn phí trước 24h
              </p>
            </div>
          </div>
        </div>
      </section>

      {user?.role === "patient" && <PatientAppointmentsSection />}

      <section id="specialties" className="max-w-7xl mx-auto px-4 lg:px-8 py-20">
        <p className="text-xs font-semibold tracking-widest text-primary uppercase">Chuyên khoa</p>
        <h2 className="font-display text-3xl sm:text-4xl font-medium text-gray-900 mt-2">Đa dạng chuyên khoa</h2>
        <p className="text-gray-500 mt-2 max-w-xl">Đội ngũ bác sĩ chuyên môn cao tại các chuyên khoa hàng đầu</p>

        <div className="mt-9 grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-4">
          {specialties?.map((s) => {
            const meta = SPECIALTY_ICON[s.slug] ?? { icon: HeartPulse, bg: "bg-blue-50", fg: "text-blue-500" };
            const Icon = meta.icon;
            return (
              <button
                key={s.id}
                onClick={() => navigate(user?.role === "patient" ? "/patient/book" : "/login")}
                className="text-left border border-gray-100 rounded-2xl p-5 hover:border-primary/40 hover:shadow-md transition-all"
              >
                <div className={`w-11 h-11 rounded-xl ${meta.bg} ${meta.fg} flex items-center justify-center mb-3`}>
                  <Icon className="w-5 h-5" />
                </div>
                <p className="font-semibold text-gray-900 text-sm">{s.name}</p>
                <p className="text-xs text-gray-400 mt-0.5">{doctorCountBySpecialty[s.id] ?? 0} bác sĩ</p>
              </button>
            );
          })}
        </div>
      </section>

      <section className="bg-gray-50 py-20">
        <div className="max-w-5xl mx-auto px-4 lg:px-8 text-center">
          <p className="text-xs font-semibold tracking-widest text-primary uppercase">Quy trình</p>
          <h2 className="font-display text-3xl sm:text-4xl font-medium text-gray-900 mt-2">Chỉ 4 bước đơn giản</h2>

          <div className="mt-12 grid sm:grid-cols-2 lg:grid-cols-4 gap-8 text-left">
            {PROCESS_STEPS.map((step, i) => (
              <div key={step.n} className="relative">
                <div className="w-12 h-12 rounded-full bg-primary text-white flex items-center justify-center font-semibold mb-4">
                  {step.n}
                </div>
                {i < PROCESS_STEPS.length - 1 && (
                  <div className="hidden lg:block absolute top-6 left-16 right-0 h-px bg-primary/20" />
                )}
                <p className="font-semibold text-gray-900 mb-1.5">{step.title}</p>
                <p className="text-sm text-gray-500">{step.desc}</p>
              </div>
            ))}
          </div>

          <button
            onClick={() => navigate(user?.role === "patient" ? "/patient/book" : "/login")}
            className="mt-12 bg-primary hover:bg-primary/90 text-white font-medium px-6 py-3 rounded-lg text-sm"
          >
            Đặt lịch khám ngay
          </button>
        </div>
      </section>

      <section id="doctors" className="max-w-7xl mx-auto px-4 lg:px-8 py-20">
        <div className="flex items-end justify-between mb-9">
          <div>
            <p className="text-xs font-semibold tracking-widest text-primary uppercase">Đội ngũ bác sĩ</p>
            <h2 className="font-display text-3xl sm:text-4xl font-medium text-gray-900 mt-2">Bác sĩ nổi bật</h2>
          </div>
          <button onClick={() => navigate("/login")} className="hidden sm:flex items-center gap-1 text-sm font-medium text-primary">
            Xem tất cả <ArrowRight className="w-4 h-4" />
          </button>
        </div>

        <div className="grid sm:grid-cols-2 lg:grid-cols-3 gap-6">
          {featuredDoctors?.map((d) => (
            <div key={d.id} className="border border-gray-100 rounded-2xl overflow-hidden hover:shadow-lg transition-shadow">
              <div className="h-44 bg-gradient-to-br from-blue-50 to-gray-100 flex items-center justify-center text-gray-300">
                <HeartPulse className="w-10 h-10" />
              </div>
              <div className="p-5">
                <p className="text-xs text-primary font-medium">
                  {d.specialty?.name} · {d.doctor_profile?.years_of_experience} năm kinh nghiệm
                </p>
                <p className="font-semibold text-gray-900 mt-1">{d.doctor_profile?.display_name}</p>
                <div className="mt-3 flex items-center justify-between">
                  <span className="flex items-center gap-1 text-xs text-gray-500">
                    <Clock className="w-3.5 h-3.5" /> Còn lịch trống
                  </span>
                  <button
                    onClick={() => navigate(user?.role === "patient" ? "/patient/book" : "/login")}
                    className="text-xs font-medium bg-primary text-white px-3 py-1.5 rounded-lg"
                  >
                    Đặt lịch
                  </button>
                </div>
              </div>
            </div>
          ))}
        </div>
      </section>

      <section className="bg-darkbg py-20">
        <div className="max-w-6xl mx-auto px-4 lg:px-8 text-center">
          <p className="text-xs font-semibold tracking-widest text-blue-300 uppercase">Đánh giá</p>
          <h2 className="font-display text-3xl sm:text-4xl font-medium text-white mt-2">Bệnh nhân nói gì về chúng tôi?</h2>

          <div className="mt-12 grid sm:grid-cols-3 gap-6">
            {TESTIMONIALS.map((t) => (
              <div key={t.name} className="bg-darksurface rounded-2xl p-6 text-left border border-white/5">
                <div className="flex gap-0.5 text-amber-400 mb-4">
                  {Array.from({ length: 5 }).map((_, i) => (
                    <Star key={i} className="w-4 h-4 fill-current" />
                  ))}
                </div>
                <p className="text-sm text-gray-300 leading-relaxed">"{t.text}"</p>
                <div className="mt-5 pt-4 border-t border-white/10 flex items-center gap-3">
                  <div className={`w-9 h-9 rounded-full ${t.color} text-white text-xs font-semibold flex items-center justify-center`}>
                    {t.initials}
                  </div>
                  <div className="text-left">
                    <p className="text-sm font-medium text-white">{t.name}</p>
                    <p className="text-xs text-gray-500">{t.date}</p>
                  </div>
                </div>
              </div>
            ))}
          </div>
        </div>
      </section>

      <section className="bg-gradient-to-r from-primary to-blue-500 py-16">
        <div className="max-w-4xl mx-auto px-4 lg:px-8 text-center">
          <h2 className="font-display text-3xl sm:text-4xl font-medium text-white">
            Chăm sóc sức khỏe bắt đầu từ hôm nay
          </h2>
          <p className="mt-3 text-blue-50 max-w-xl mx-auto">
            Đừng để bệnh chờ đợi. Đặt lịch khám với bác sĩ chuyên khoa ngay bây giờ — nhanh, tiện và hoàn toàn miễn phí.
          </p>
          <div className="mt-7 flex items-center justify-center gap-3 flex-wrap">
            <button
              onClick={() => navigate(user?.role === "patient" ? "/patient/book" : "/login")}
              className="bg-white text-primary font-medium px-6 py-3 rounded-lg text-sm"
            >
              Đặt lịch miễn phí →
            </button>
            <a
              href="tel:1900123456"
              className="flex items-center gap-2 border border-white/40 text-white font-medium px-6 py-3 rounded-lg text-sm"
            >
              1900 123 456
            </a>
          </div>
        </div>
      </section>

      <PublicFooter />
      {user?.role === "patient" && <ChatWidget />}
    </div>
  );
}