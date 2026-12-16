import axios from "axios";
import { learnerApi } from "./api";
import type {
  AuthSuccessResponse,
  LearnerPreferences,
  LoginPayload,
  MeResponse,
  MessageResponse,
  PreferencesResponse,
  RegisterPayload,
  RegisterResponse,
  ResetPasswordPayload,
  UpdateProfilePayload,
  UpdateProfileResponse,
  VerificationRequiredResponse,
  VerifyOtpPayload,
} from "@/types/learner";

// Learner auth and profile calls (routes/mobile.php, the same APIs the mobile app uses).
// Errors are thrown as axios errors: use parseApiError() from ./api for messages.

/** POST /api/auth/register — creates the account. With email verification on it emails a 6-digit code (no token yet); with it off it returns a token and the student. */
export const register = (payload: RegisterPayload) =>
  learnerApi.post<RegisterResponse>("/auth/register", payload).then((r) => r.data);

/** POST /api/auth/verify-otp — verifies the email and signs the learner in (returns a token). */
export const verifyOtp = (payload: VerifyOtpPayload) =>
  learnerApi.post<AuthSuccessResponse>("/auth/verify-otp", payload).then((r) => r.data);

/** POST /api/auth/resend-otp — 404 for an unknown email, 409 if already verified. */
export const resendOtp = (email: string) =>
  learnerApi.post<MessageResponse>("/auth/resend-otp", { email }).then((r) => r.data);

/**
 * POST /api/auth/login — returns a token. Unverified emails get a 403
 * (see verificationRequired()); wrong credentials a 422.
 */
export const login = (payload: LoginPayload) =>
  learnerApi.post<AuthSuccessResponse>("/auth/login", payload).then((r) => r.data);

/** POST /api/auth/forgot-password — always the same answer, whether or not the email exists. */
export const forgotPassword = (email: string) =>
  learnerApi.post<MessageResponse>("/auth/forgot-password", { email }).then((r) => r.data);

/** POST /api/auth/reset-password — with the emailed code. */
export const resetPassword = (payload: ResetPasswordPayload) =>
  learnerApi.post<MessageResponse>("/auth/reset-password", payload).then((r) => r.data);

/** POST /api/auth/logout — revokes the current token. Never redirects on 401. */
export const logout = () =>
  learnerApi.post<MessageResponse>("/auth/logout", {}, { skipAuthRedirect: true }).then((r) => r.data);

/** GET /api/me — profile, entitlements and latest AIKS. */
export const getMe = (options: { skipAuthRedirect?: boolean } = {}) =>
  learnerApi.get<MeResponse>("/me", options).then((r) => r.data);

/** PUT /api/me — full_name, phone and country only. */
export const updateMe = (payload: UpdateProfilePayload) =>
  learnerApi.put<UpdateProfileResponse>("/me", payload).then((r) => r.data);

/** PATCH /api/me/preferences — merged into the saved preferences. */
export const updatePreferences = (preferences: LearnerPreferences) =>
  learnerApi.patch<PreferencesResponse>("/me/preferences", { preferences }).then((r) => r.data);

/** The 403 body when login is refused because the email is not verified, else null. */
export function verificationRequired(error: unknown): VerificationRequiredResponse | null {
  if (!axios.isAxiosError(error) || error.response?.status !== 403) return null;
  const body = error.response.data as Partial<VerificationRequiredResponse> | undefined;
  return body?.requires_verification ? (body as VerificationRequiredResponse) : null;
}
