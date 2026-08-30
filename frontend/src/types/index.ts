export type UserRole = "patient" | "doctor" | "admin" | "receptionist";

export interface AuthUser {
  id: number;
  role: UserRole;
  email?: string;
  phone?: string;
}

export interface Specialty {
  id: number;
  name: string;
  slug: string;
  description?: string;
}

export interface DoctorProfile {
  display_name: string;
  biography?: string;
  years_of_experience: number;
  avatar?: string;
  consultation_fee: number;
  hospital_name?: string;
  specialty_tags?: string; // chuỗi phân cách dấu phẩy, vd "Siêu âm tim,Tăng huyết áp"
}

export interface Doctor {
  id: number;
  license_number: string;
  primary_specialty_id: number;
  doctor_profile?: DoctorProfile;
  specialty?: Specialty;
  rating_average?: number | null;
  rating_count?: number;
  patient_count?: number;
  has_slot_today?: boolean;
  doctor_qualifications?: DoctorQualification[];
  doctor_experiences?: DoctorExperience[];
  doctor_schedules?: DoctorSchedule[];
}

export interface DoctorQualification {
  id: number;
  qualification_type?: string;
  institution?: string;
  title?: string;
  year?: number;
}

export interface DoctorExperience {
  id: number;
  organization?: string;
  position?: string;
  start_date?: string;
  end_date?: string;
}

export interface DoctorSchedule {
  id: number;
  day_of_week: number; // 0=CN ... 6=T7
  shift: "morning" | "afternoon" | "evening";
  start_time: string;
  end_time: string;
}

export type AppointmentStatus =
  | "pending" | "confirmed" | "checked_in" | "in_progress" | "completed" | "cancelled" | "no_show";

export interface PatientMedicalHistoryItem {
  id: number;
  condition_name: string;
  diagnosed_at?: string;
  status?: string;
}

export interface PatientMedicationItem {
  id: number;
  medication_name: string;
  dosage?: string;
  frequency?: string;
}

export interface Appointment {
  id: number;
  patient_id: number;
  doctor_id: number;
  specialty_id?: number;
  scheduled_at: string;
  duration_minutes: number;
  status: AppointmentStatus;
  patient_note?: string;
  doctor_visit_note?: string;
  doctor?: Doctor;
  specialty?: Specialty;
  patient?: PatientProfile & {
    patient_allergies?: PatientAllergy[];
    patient_medical_history?: PatientMedicalHistoryItem[];
    patient_medications?: PatientMedicationItem[];
  };
  medical_record?: MedicalRecord;
}

export interface DoctorOverviewStats {
  today_count: number;
  waiting_count: number;
  patients_this_month: number;
  patients_total: number;
  rating_average: number | null;
  review_count: number;
}

export interface DoctorScheduleRule extends DoctorSchedule {
  room?: string;
}

export interface DoctorPatientSummary {
  id: number;
  full_name: string;
  date_of_birth?: string;
  gender?: string;
  visit_count: number;
  user?: { email?: string; phone?: string };
}

export interface Article {
  id: number;
  title: string;
  slug: string;
  excerpt?: string;
  content?: string;
  category: string;
  author_type: "doctor" | "admin";
  admin_author_name?: string;
  doctor?: Doctor;
  read_minutes: number;
  view_count: number;
  is_featured: boolean;
  published_at: string;
}

export interface ChatMessage {
  id?: number;
  role: "user" | "assistant" | "system";
  content: string;
  created_at?: string;
}

export interface PatientAllergy {
  id: number;
  allergen: string;
  reaction?: string;
  severity?: string;
}

export interface PatientProfile {
  id: number;
  full_name: string;
  date_of_birth?: string;
  gender?: string;
  address?: string;
  blood_type?: string;
  weight_kg?: number;
  height_cm?: number;
  user?: { email?: string; phone?: string };
  patient_allergies?: PatientAllergy[];
}

export interface PatientStats {
  completed_appointments: number;
  upcoming_appointments: number;
  prescription_count: number;
}

export interface LabResult {
  id: number;
  test_name: string;
  result_value: string;
  reference_range?: string;
  evaluation?: "normal" | "high" | "low";
}

export interface PrescriptionItem {
  id: number;
  medication_name: string;
  dosage?: string;
  frequency_per_day?: number;
  duration_days?: number;
  instructions?: string;
}

export interface Prescription {
  id: number;
  created_at: string;
  prescription_items?: PrescriptionItem[];
  medical_record?: MedicalRecord;
}

export interface MedicalRecord {
  id: number;
  appointment_id: number;
  clinical_notes?: string;
  diagnosis?: string;
  treatment_plan?: string;
  blood_pressure?: string;
  heart_rate?: number;
  spo2?: number;
  weight_at_visit?: number;
  advice_note?: string;
  follow_up_note?: string;
  overall_rating?: number;
  is_published: boolean;
  created_at: string;
  doctor?: Doctor;
  appointment?: Appointment;
  prescriptions?: Prescription[];
  medical_record_lab_results?: LabResult[];
}

export interface AppNotification {
  id: number;
  type: string;
  title: string;
  content?: string;
  is_read: boolean;
  created_at: string;
}