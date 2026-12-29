import api from "@/lib/public/api";
import { learnerApi } from "@/lib/learner/api";

export interface StudentRegisterPayload {
  name: string;
  email: string;
  password: string;
}

export interface StudentLoginPayload {
  email: string;
  password: string;
}

export interface StudentAuthResponse {
  message: string;
  token?: string;
  uuid?: string;
  name?: string;
  full_name?: string;
  email?: string;
  registration_id?: string;
  last_login_at?: string;
}

export async function registerStudent(payload: StudentRegisterPayload): Promise<StudentAuthResponse> {
  const { data } = await api.post<StudentAuthResponse>("api/student/register", payload);
  return data;
}

export async function loginStudent(payload: StudentLoginPayload): Promise<StudentAuthResponse> {
  const { data } = await api.post<StudentAuthResponse>("api/student/login", payload);
  return data;
}

export function persistStudentSession(data: StudentAuthResponse) {
  const token = data.token || data.uuid;
  if (token) {
    localStorage.setItem("aixx_student_token", token);
  }
  // Prefer full_name if provided, fallback to name
  const candidateName = data.full_name || data.name;
  if (candidateName) {
    localStorage.setItem("aixx_candidate_name", candidateName);
  }
  if (data.email) {
    localStorage.setItem("aixx_candidate_email", data.email);
  }
  if (data.registration_id) {
    localStorage.setItem("aixx_candidate_reg_id", data.registration_id);
  }
  window.dispatchEvent(new Event("aixx-auth-change"));
}

export function clearStudentSession() {
  localStorage.removeItem("aixx_student_token");
  localStorage.removeItem("aixx_candidate_name");
  localStorage.removeItem("aixx_candidate_email");
  localStorage.removeItem("aixx_candidate_reg_id");
  window.dispatchEvent(new Event("aixx-auth-change"));
}

// ─── Course helpers ────────────────────────────────────────
export interface Course {
  registration_id: string;
  course_id?: string;
  title: string;
  description: string;
  status?: string;
  passed?: boolean;
  test_score?: number | null;
  enrolled_at?: string | null;
}

export interface EnrollmentResponse {
  message: string;
  candidate_name?: string;
  registration_id?: string;
  courses: Course[];
}

// These calls act on the signed-in learner (bearer token). Without a valid session
// learnerApi sends the visitor to /signin and back.

/** All courses of the signed-in learner. */
export async function fetchMyCourses(): Promise<Course[]> {
  const { data } = await learnerApi.get<Course[]>("/certificate/my-courses");
  return data;
}

/** Enrol the signed-in learner in a course. */
export async function enrollInCourse(course: { id: string; title: string; description?: string }): Promise<EnrollmentResponse> {
  const { data } = await learnerApi.post<EnrollmentResponse>("/certificate/enroll-course", {
    course_id: course.id,
    course_title: course.title,
    description: course.description || "",
  });
  return data;
}

/** Remove a course from the signed-in learner. */
export async function unenrollFromCourse(courseId: string): Promise<EnrollmentResponse> {
  const { data } = await learnerApi.post<EnrollmentResponse>("/certificate/unenroll-course", { course_id: courseId });
  return data;
}

/** Emails a new code to someone who is already registered for the certificate. */
export async function resendCertificateCode(email: string) {
  await api.post("api/certificate/register-or-login", { email });
}

/** Exchanges the emailed code for the certificate portal token and stores the session. */
export async function verifyCertificateCode(email: string, otp: string): Promise<StudentAuthResponse & { token: string }> {
  const { data } = await api.post("api/certificate/verify-code", { email, otp });
  localStorage.setItem("aixx_certificate_token", data.token);
  persistStudentSession(data);
  return data;
}
