import axios, { AxiosError } from "axios";
import { clearLearnerToken, getLearnerToken } from "./storage";

// Client for the learner APIs (routes/mobile.php), which authenticate with a Sanctum
// bearer token only. Unlike the admin client in src/lib/api.ts it sends no cookies
// and needs no CSRF token.

const getBaseUrl = () => {
  const url = process.env.NEXT_PUBLIC_API_URL || "http://127.0.0.1:8000";
  return `${url.replace(/\/+$/, "")}/api`;
};

const SIGNIN_PATH = "/signin";

declare module "axios" {
  interface AxiosRequestConfig {
    /**
     * On 401, still clear the token but do not redirect to /signin.
     * For background checks (e.g. loading GET me on a public page) and logout.
     */
    skipAuthRedirect?: boolean;
  }
}

export const learnerApi = axios.create({
  baseURL: getBaseUrl(),
  withCredentials: false,
  headers: {
    Accept: "application/json",
    "Content-Type": "application/json",
    // Tells the API this is the website, so sign-in returns a token that expires.
    "X-Client": "web",
  },
  timeout: 30000,
});

learnerApi.interceptors.request.use((config) => {
  const token = getLearnerToken();
  if (token) {
    config.headers.Authorization = `Bearer ${token}`;
  }
  return config;
});

learnerApi.interceptors.response.use(
  (response) => response,
  (error: AxiosError) => {
    if (error.response?.status === 401 && typeof window !== "undefined") {
      clearLearnerToken();

      const { pathname, search } = window.location;
      if (pathname !== SIGNIN_PATH && !error.config?.skipAuthRedirect) {
        const redirect = encodeURIComponent(`${pathname}${search}`);
        window.location.assign(`${SIGNIN_PATH}?redirect=${redirect}`);
      }
    }
    return Promise.reject(error);
  }
);

export interface ApiError {
  status: number | null;
  /** One readable message, safe to show to the user. */
  message: string;
  /** Laravel validation errors by field (422 responses), e.g. { email: ["The email field is required."] }. */
  fieldErrors: Record<string, string[]>;
}

interface LaravelErrorBody {
  message?: string;
  errors?: Record<string, string[] | string>;
}

/** Turns any error from learnerApi (or elsewhere) into a readable message plus per-field errors. */
export function parseApiError(error: unknown, fallback = "Something went wrong. Please try again."): ApiError {
  if (axios.isAxiosError(error)) {
    if (!error.response) {
      const message =
        error.code === "ECONNABORTED"
          ? "The server took too long to respond. Please try again."
          : "Cannot reach the server. Please check your connection and try again.";
      return { status: null, message, fieldErrors: {} };
    }

    const { status } = error.response;
    const body = (error.response.data ?? {}) as LaravelErrorBody;

    if (status === 422 && body.errors && typeof body.errors === "object") {
      const fieldErrors: Record<string, string[]> = {};
      for (const [field, messages] of Object.entries(body.errors)) {
        fieldErrors[field] = Array.isArray(messages) ? messages : [String(messages)];
      }
      const all = Object.values(fieldErrors).flat();
      return { status, message: all.length ? all.join(" ") : body.message || fallback, fieldErrors };
    }

    return { status, message: body.message || fallback, fieldErrors: {} };
  }

  if (error instanceof Error && error.message) {
    return { status: null, message: error.message, fieldErrors: {} };
  }

  return { status: null, message: fallback, fieldErrors: {} };
}

export default learnerApi;
