import { format, parseISO } from "date-fns";
import { vi } from "date-fns/locale";
import {
  CartesianGrid,
  Line,
  LineChart,
  ResponsiveContainer,
  Tooltip,
  XAxis,
  YAxis,
} from "recharts";

interface AppointmentTrendChartProps {
  data: { date: string; total: number }[];
}

export default function AppointmentTrendChart({ data }: AppointmentTrendChartProps) {
  return (
    <div className="h-64">
      <ResponsiveContainer width="100%" height="100%">
        <LineChart data={data}>
          <CartesianGrid strokeDasharray="3 3" stroke="#f1f5f9" />
          <XAxis
            dataKey="date"
            tickFormatter={(date: string) => format(parseISO(date), "dd/MM")}
            tick={{ fontSize: 12, fill: "#9ca3af" }}
            axisLine={false}
            tickLine={false}
          />
          <YAxis
            allowDecimals={false}
            tick={{ fontSize: 12, fill: "#9ca3af" }}
            axisLine={false}
            tickLine={false}
            width={30}
          />
          <Tooltip
            labelFormatter={(date) => format(parseISO(String(date)), "dd/MM/yyyy", { locale: vi })}
            formatter={(value) => [`${value} lịch hẹn`, ""]}
            contentStyle={{ borderRadius: 8, fontSize: 13, border: "1px solid #e5e7eb" }}
          />
          <Line
            type="monotone"
            dataKey="total"
            stroke="#3B82F6"
            strokeWidth={2.5}
            dot={{ r: 3 }}
            activeDot={{ r: 5 }}
          />
        </LineChart>
      </ResponsiveContainer>
    </div>
  );
}
