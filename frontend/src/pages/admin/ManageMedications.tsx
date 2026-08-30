import { useQuery } from "@tanstack/react-query";
import { Plus, Pill } from "lucide-react";
import { api } from "../../services/api";

interface Medication {
  id: number;
  name: string;
  generic_name?: string;
  description?: string;
  is_active: boolean;
}

export default function ManageMedications() {
  const { data, isLoading } = useQuery({
    queryKey: ["admin-medications"],
    queryFn: async () => (await api.get<{ medications: Medication[] }>("/admin/medications")).data.medications,
  });

  return (
    <div className="max-w-4xl mx-auto space-y-6">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <div>
          <h1 className="text-xl font-bold text-gray-900 dark:text-white">Danh mục thuốc</h1>
          <p className="text-sm text-gray-500 dark:text-gray-400">
            Dữ liệu dùng chung cho đơn thuốc và chatbot AI tham khảo
          </p>
        </div>
        <button className="inline-flex items-center gap-2 bg-primary hover:bg-primary/90 text-white text-sm font-medium px-4 py-2.5 rounded-lg">
          <Plus className="w-4 h-4" /> Thêm thuốc
        </button>
      </div>

      <div className="grid sm:grid-cols-2 gap-3">
        {isLoading && [1, 2, 3, 4].map((i) => <div key={i} className="skeleton h-20 w-full" />)}

        {data?.map((m) => (
          <div
            key={m.id}
            className="bg-white dark:bg-darksurface rounded-xl border border-gray-100 dark:border-gray-800 p-4 flex gap-3"
          >
            <div className="w-10 h-10 rounded-lg bg-secondary/10 text-secondary flex items-center justify-center shrink-0">
              <Pill className="w-5 h-5" />
            </div>
            <div>
              <p className="font-medium text-gray-900 dark:text-white">{m.name}</p>
              <p className="text-xs text-gray-500 dark:text-gray-400">{m.generic_name}</p>
              <p className="text-xs text-gray-400 mt-1">{m.description}</p>
            </div>
          </div>
        ))}
      </div>
    </div>
  );
}
