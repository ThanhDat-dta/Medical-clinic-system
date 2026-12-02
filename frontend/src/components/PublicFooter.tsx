import { MapPin, Phone } from "lucide-react";
import { useQuery } from "@tanstack/react-query";
import { api } from "../services/api";

const COLUMNS = [
  {
    title: "Chuyên khoa",
    links: ["Nội tổng quát", "Nhi khoa", "Sản - Phụ khoa", "Da liễu", "Tai - Mũi - Họng", "Răng - Hàm - Mặt"],
  },
  {
    title: "Dịch vụ",
    links: ["Đặt lịch khám", "Tư vấn AI", "Hồ sơ bệnh án", "Đơn thuốc điện tử"],
  },
  {
    title: "Hỗ trợ",
    links: ["Hướng dẫn sử dụng", "Câu hỏi thường gặp", "Chính sách bảo mật", "Liên hệ chúng tôi"],
  },
];

export default function PublicFooter() {
  const { data } = useQuery({
    queryKey: ["public", "clinic-info"],
    queryFn: async () =>
      (await api.get<{
        clinic_info: {
          clinic_address: string | null;
          clinic_phone: string | null;
        };
      }>("/clinic-info")).data.clinic_info,
    staleTime: 30_000,
  });
  return (
    <footer id="contact" className="bg-darkbg text-gray-300">
      <div className="max-w-7xl mx-auto px-4 lg:px-8 py-14 grid grid-cols-2 md:grid-cols-5 gap-8">
        <div className="col-span-2">
          <div className="flex items-center gap-2 mb-3">
            <img src="/clinic-logo.svg" alt="" className="h-9 w-9 rounded-xl" />
            <span className="font-semibold text-white">Phòng Khám Master</span>
          </div>
          <p className="text-sm text-gray-400 max-w-xs">
            Nền tảng đặt lịch khám bệnh trực tuyến, kết nối bệnh nhân với bác sĩ chuyên khoa uy tín, hỗ trợ tư vấn AI 24/7.
          </p>
        </div>

        {COLUMNS.map((col) => (
          <div key={col.title}>
            <p className="font-semibold text-white mb-3 text-sm">{col.title}</p>
            <ul className="space-y-2 text-sm text-gray-400">
              {col.links.map((l) => (
                <li key={l}>
                  <a href="#" className="hover:text-white transition-colors">
                    {l}
                  </a>
                </li>
              ))}
            </ul>
          </div>
        ))}
      </div>

      <div className="border-t border-white/10">
        <div className="max-w-7xl mx-auto px-4 lg:px-8 py-4 flex flex-col sm:flex-row items-center justify-between gap-2 text-xs text-gray-500">
          <p>© 2026 Phòng Khám Master. Bảo lưu mọi quyền.</p>
          <div className="flex items-center gap-4">
            {data?.clinic_address && (
              <span className="flex items-center gap-1.5">
                <MapPin className="w-3.5 h-3.5" /> {data.clinic_address}
              </span>
            )}
            {data?.clinic_phone && (
              <span className="flex items-center gap-1.5">
                <Phone className="w-3.5 h-3.5" /> {data.clinic_phone}
              </span>
            )}
          </div>
        </div>
      </div>
    </footer>
  );
}