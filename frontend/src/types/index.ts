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
  specialty_tags?: string;
  default_room?: string;
}

export interface Doctor {
  id: number;
  license_number: string;
  primary_specialty_id: number;
  employment_status?: "active" | "on_leave" | "inactive";
  doctor_profile?: DoctorProfile;
  specialty?: Specialty;
  user?: { email?: string; phone?: string };
  rating_average?: number | null;
  rating_count?: number;
  total_patients?: number;
  appointments_this_week?: number;
  patient_count?: number;
  has_slot_today?: boolean;
  doctor_qualifications?: DoctorQualification[];
  doctor_experiences?: DoctorExperience[];
  doctor_schedules?: DoctorSchedule[];
}

export interface DoctorQualification {
  id: number;
  doctor_id?: number;
  doctor?: Doctor;
  qualification_type?: string;
  institution?: string;
  title?: string;
  year?: number;
  certificate_file?: string;
  has_certificate_file?: boolean;
  verified_status?: "pending" | "verified" | "rejected";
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
  day_of_week: number;
  shift: "morning" | "afternoon" | "evening";
  start_time: string;
  end_time: string;
  room?: string;
  status?: "pending" | "approved" | "rejected";
  doctor_note?: string;
  created_at?: string;
}

export interface DoctorScheduleRule extends DoctorSchedule {
  doctor_id?: number;
  doctor?: Doctor;
  slot_duration_minutes?: number;
  max_capacity_percent?: number;
  room?: string;
}

export interface ScheduleRequestGroup {
  group_key: string;
  doctor_id: number;
  doctor: Doctor;
  submitted_date: string;
  note?: string;
  rows: DoctorSchedule[];
}

export interface DoctorOverviewStats {
  today_count: number;
  waiting_count: number;
  patients_this_month: number;
  patients_total: number;
  rating_average: number | null;
  review_count: number;
}

export interface DoctorPatientSummary {
  id: number;
  full_name: string;
  date_of_birth?: string;
  gender?: "male" | "female" | "other";
  visit_count: number;
  user?: { email?: string; phone?: string };
}

export interface Article {
  id: number;
  title: string;
  slug: string;
  excerpt?: string;
  content?: string;
  cover_image_url?: string | null;
  content_images?: string[] | null;
  category: string;
  author_type: "doctor" | "admin";
  admin_author_name?: string;
  doctor?: Doctor;
  read_minutes: number;
  view_count: number;
  is_featured: boolean;
  status?: "draft" | "pending" | "published";
  is_published?: boolean;
  published_at: string;
  created_at?: string;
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
  severity?: "mild" | "moderate" | "severe";
}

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

export interface PatientProfile {
  id: number;
  full_name: string;
  avatar?: string | null;
  date_of_birth?: string;
  gender?: string;
  address?: string;
  blood_type?: string;
  weight_kg?: number;
  height_cm?: number;
  user?: { email?: string; phone?: string };
  patient_allergies?: PatientAllergy[];
  emergency_contacts?: EmergencyContact[];
}

export interface EmergencyContact {
  id: number;
  name: string;
  relationship?: string;
  phone: string;
}

export interface PatientStats {
  completed_appointments: number;
  upcoming_appointments: number;
  prescription_count: number;
}

export type AppointmentStatus =
  | "pending" | "confirmed" | "checked_in" | "in_progress" | "completed" | "cancelled" | "no_show" | "late";

export interface Appointment {
  id: number;
  patient_id: number;
  doctor_id: number;
  specialty_id?: number;
  scheduled_at: string;
  duration_minutes: number;
  queue_number?: number | null;
  booking_source?: "online" | "walk_in";
  appointment_type?: "quick_followup" | "regular" | "first_visit" | "deep_consultation" | "emergency" | "internal";
  status: AppointmentStatus;
  cancellation_requested_at?: string | null;
  patient_note?: string;
  doctor_visit_note?: string;
  cancel_reason?: string;
  doctor?: Doctor;
  specialty?: Specialty;
  patient?: PatientProfile & {
    patient_allergies?: PatientAllergy[];
    patient_medical_history?: PatientMedicalHistoryItem[];
    patient_medications?: PatientMedicationItem[];
  };
  medical_record?: MedicalRecord;
}

export type ClinicReviewStatus = "pending" | "approved" | "rejected";

export interface ClinicReview {
  id: number;
  appointment_id: number;
  patient_id: number;
  doctor_id: number;
  rating: number;
  doctor_rating?: number | null;
  staff_rating?: number | null;
  wait_rating?: number | null;
  facility_rating?: number | null;
  tags: string[];
  comment: string;
  is_anonymous: boolean;
  status: ClinicReviewStatus;
  created_at: string;
  patient?: PatientProfile;
  doctor?: Doctor;
  appointment?: Appointment;
}

export interface PublicClinicReview {
  id: number;
  rating: number;
  comment: string;
  tags: string[];
  patient_name: string;
  initials: string;
  is_anonymous: boolean;
  created_at: string;
  doctor_name: string;
  specialty_name?: string | null;
  verified: boolean;
}

export interface ClinicReviewSummary {
  average: number;
  count: number;
  distribution: number[];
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
  medication_id?: number | null;
  medication_name: string;
  dosage?: string;
  frequency_per_day?: number;
  duration_days?: number;
  quantity_mode?: "scheduled" | "manual";
  units_per_dose?: number | null;
  total_quantity?: number | null;
  instructions?: string;
  medication?: Medication;
}

export interface Prescription {
  id: number;
  created_at: string;
  dispensing_status?: "prescribed" | "dispensed" | "cancelled";
  dispensed_at?: string | null;
  prescription_items?: PrescriptionItem[];
  medical_record?: MedicalRecord;
}

export interface MedicalRecord {
  id: number;
  appointment_id: number;
  clinical_notes?: string;
  diagnosis: string;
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

export interface Medication {
  id: number;
  name: string;
  generic_name?: string;
  description?: string;
  indication?: string;
  contraindications?: string;
  common_side_effects?: string;
  category?: string;
  stock_quantity: number;
  dispensing_unit?: string;
  package_name?: string;
  units_per_package?: number;
  unit_price: number;
  expiry_date?: string;
  low_stock_threshold: number;
  is_active: boolean;
}

export interface StockMovement {
  id: number;
  medication_id: number;
  movement_type: "opening_balance" | "received" | "dispensed" | "returned" | "adjustment";
  quantity_delta: number;
  package_quantity?: number | null;
  package_name?: string | null;
  prescription_id?: number | null;
  reason?: string | null;
  created_at: string;
  user?: { email?: string };
}

export interface ClinicSettings {
  id: number;
  opening_time: string;
  closing_time: string;
  max_patients_per_day: number;
  default_slot_duration_minutes: number;
  allow_online_booking: boolean;
  require_admin_approval: boolean;
  auto_email_confirmation: boolean;
  clinic_name: string;
  clinic_address?: string;
  clinic_phone?: string;
  clinic_email?: string;
}

export interface PermissionRole {
  key: string;
  label: string;
  description: string;
  count: number;
}

export interface AuditLog {
  id: number;
  user_id: number;
  action: string;
  entity_type?: string;
  entity_id?: number;
  metadata?: Record<string, any>;
  created_at: string;
  user?: { email?: string; phone?: string };
}