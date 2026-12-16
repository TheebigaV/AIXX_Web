// Types for the learner (student) auth APIs in routes/mobile.php (Api\Mobile\AuthController).

export type LearnerPreferences = Record<string, unknown>;

/** `profile` in GET /api/me, `student` in login / verify-otp responses. */
export interface LearnerProfile {
  id: number;
  uuid: string;
  registration_id: string | null;
  full_name: string;
  email: string;
  phone: string | null;
  country: string | null;
  gender: string | null;
  company_name: string | null;
  academic_institution: string | null;
  avatar_url: string | null;
  email_verified_at: string | null;
  preferences: LearnerPreferences;
  last_login_at: string | null;
}

export interface LearnerEntitlements {
  enrolled_courses: unknown[];
  is_ambassador: boolean;
}

export interface LearnerAiks {
  score: number;
  level: string;
  created_at: string;
}

/** GET /api/me */
export interface MeResponse {
  profile: LearnerProfile;
  entitlements: LearnerEntitlements;
  aiks: LearnerAiks | null;
}

/** POST /api/auth/register */
export interface RegisterPayload {
  full_name: string;
  email: string;
  password: string;
  phone?: string | null;
  country?: string | null;
  referral_code?: string | null;
}

export interface RegisterResponse {
  message: string;
  email: string;
  registration_id: string;
  /** false when LEARNER_EMAIL_VERIFICATION is off: token and student are returned straight away. */
  requires_verification?: boolean;
  token?: string;
  student?: LearnerProfile;
}

export interface LoginPayload {
  email: string;
  password: string;
}

export interface VerifyOtpPayload {
  email: string;
  otp: string;
}

export interface ResetPasswordPayload {
  email: string;
  otp: string;
  password: string;
}

/** POST /api/auth/login and /api/auth/verify-otp */
export interface AuthSuccessResponse {
  message: string;
  token: string;
  student: LearnerProfile;
}

/** 403 from POST /api/auth/login when the email is not verified yet. */
export interface VerificationRequiredResponse {
  message: string;
  requires_verification: true;
  email: string;
}

/** PUT /api/me */
export interface UpdateProfilePayload {
  full_name?: string;
  phone?: string | null;
  country?: string | null;
}

export interface UpdateProfileResponse {
  message: string;
  profile: LearnerProfile;
}

/** PATCH /api/me/preferences */
export interface PreferencesResponse {
  message: string;
  preferences: LearnerPreferences;
}

export interface MessageResponse {
  message: string;
}
