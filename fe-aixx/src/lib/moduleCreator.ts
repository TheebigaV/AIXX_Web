import { api } from '@/lib/api';

/* Module Creator: AI-assisted curriculum development (generation, review workflow, providers). */

export type Stage = 'sme1' | 'sme2' | 'ecs' | 'release';
export type ItemStatus = 'draft' | 'in_review' | 'approved' | 'published' | 'rejected' | 'archived';
export type Bank = 'module' | 'certification';
export type Action = 'approve' | 'reject' | 'edit' | 'request_regeneration' | 'publish' | 'archive' | 'new_version';

export interface Capabilities {
  permissions: string[];
  stages: { stage: Stage; label: string; can_act: boolean }[];
  max_questions_per_run: number;
}

export interface Reference { title: string; section?: string; url?: string }

export interface TrailEntry {
  id: number;
  action: string;
  stage: Stage | null;
  reviewer: { id: number; name: string } | null;
  comment: string | null;
  changes: Record<string, { from: unknown; to: unknown }> | null;
  at: string;
}

export interface ModuleRef { id: number; module_index: number; title: string }

export interface ReviewQuestion {
  id: number;
  training_id: number;
  module: ModuleRef | null;
  bank: Bank;
  version: number;
  supersedes_id: number | null;
  open_version_id: number | null;
  question: string;
  options: Record<string, string>;
  correct_answer: string;
  explanation: string | null;
  option_explanations: Record<string, string> | null;
  competency_tag: string | null;
  difficulty: 'easy' | 'medium' | 'hard' | null;
  references: Reference[];
  status: ItemStatus;
  review_stage: Stage | null;
  review_stage_label: string | null;
  source: string;
  ai_generation_run_id: number | null;
  updated_at: string;
  allowed_actions: Action[];
  review_trail?: TrailEntry[];
  history?: { id: number; version: number; status: ItemStatus }[];
}

export interface LessonPayload {
  competency_area: string;
  operational_boundary: string;
  objectives: string[];
  terminology: string[];
  cards: { heading: string; body: string; type: 'text' | 'warning' }[];
  scenarios: { title: string; description: string; image_url?: string | null }[];
  summary: string[];
}

export interface ChecksPayload { knowledge_checks: { question: string; suggested_answer: string }[] }

export interface ContentDraft {
  id: number;
  kind: 'lesson' | 'knowledge_checks';
  lang: string;
  training_id: number;
  module: ModuleRef | null;
  status: ItemStatus;
  review_stage: Stage | null;
  review_stage_label: string | null;
  source: string;
  ai_generation_run_id: number | null;
  published_at: string | null;
  updated_at: string;
  allowed_actions: Action[];
  summary?: string;
  payload?: LessonPayload | ChecksPayload;
  current_live?: Partial<LessonPayload> | ChecksPayload | null;
  review_trail?: TrailEntry[];
}

export interface GenerationRun {
  id: number;
  kind: string;
  status: 'queued' | 'running' | 'completed' | 'failed';
  training_id: number;
  module: ModuleRef | null;
  question_id: number | null;
  provider: string;
  model: string;
  prompt_version: string;
  requested_count: number;
  created_count: number;
  rejected_count: number;
  options: Record<string, unknown> | null;
  input_tokens: number;
  output_tokens: number;
  cost_usd: number;
  error: string | null;
  requested_by: { id: number; name: string } | null;
  created_at: string;
  completed_at: string | null;
  rejected_items?: { index: number; question: string | null; reasons: string[] }[];
  questions?: { id: number; bank: Bank; question: string; status: ItemStatus; review_stage: Stage | null; difficulty: string | null }[];
  content_drafts?: { id: number; kind: string; lang: string; status: ItemStatus; review_stage: Stage | null }[];
}

export interface Provider {
  name: string;
  label: string;
  driver: string;
  integrated: boolean;
  model: string;
  base_url: string | null;
  is_enabled: boolean;
  is_default: boolean;
  api_key_set: boolean;
  api_key_source: 'admin' | 'env' | null;
  api_key_hint: string | null;
  input_cost_per_million: number;
  output_cost_per_million: number;
  monthly_budget_usd: number | null;
  spent_this_month_usd: number;
  budget_exceeded: boolean;
  settings: { temperature?: number };
  updated_at: string | null;
}

export interface UsageTotals {
  runs: number;
  completed: number;
  failed: number;
  questions_created: number;
  input_tokens: number;
  output_tokens: number;
  cost_usd: number;
}

export interface Usage {
  month: string;
  totals: UsageTotals;
  by_provider: (UsageTotals & { provider: string; monthly_budget_usd: number | null })[];
  by_requester: (UsageTotals & { user_id: number | null; name: string | null })[];
}

export interface Paginated<T> { data: T[]; current_page: number; last_page: number; total: number; per_page: number }

export interface TrainingOption { id: number; name: string; slug?: string; type?: string }
export interface ModuleOption { id: number; module_index: number; title: string; is_published: boolean }

export interface Blueprint {
  training_id: number;
  total_questions: number;
  pass_mark: number;
  max_attempts: number | null;
  question_source: 'module_bank' | 'certification_bank';
  group_by: 'module' | 'competency';
  bank_size: number;
  topics: { module_index?: number; competency_tag?: string; competency_area?: string; topic: string; min: number; max: number; pool_size: number; pool_short: boolean }[];
  max_possible_questions: number;
}

export const PERMISSIONS = {
  generate: 'ai-generate',
  manage: 'ai-manage',
  sme: 'curriculum-review-sme',
  ecs: 'curriculum-review-ecs',
  publish: 'curriculum-publish',
} as const;

export const STATUS_LABELS: Record<ItemStatus, string> = {
  draft: 'Draft',
  in_review: 'In review',
  approved: 'Approved',
  published: 'Published',
  rejected: 'Rejected',
  archived: 'Archived',
};

/** Readable message from an API error ({message, reasons} or Laravel validation errors). */
export function errorMessage(error: unknown): string {
  const data = (error as { response?: { data?: { message?: string; reasons?: string[]; errors?: Record<string, string[]> } } })?.response?.data;
  if (data?.errors) return Object.values(data.errors).flat().join(' ');
  if (data?.reasons?.length) return `${data.message ?? 'Invalid'} ${data.reasons.join(' ')}`;
  return data?.message ?? (error instanceof Error ? error.message : 'Something went wrong.');
}

type Params = Record<string, string | number | boolean | undefined | null>;
const clean = (params: Params) => Object.fromEntries(Object.entries(params).filter(([, v]) => v !== undefined && v !== null && v !== ''));

export const moduleCreator = {
  capabilities: () => api.get<{ data: Capabilities }>('/api/admin/module-creator/capabilities').then((r) => r.data.data),
  // The admin course list is a Laravel resource collection: { data: [...] }.
  trainings: () =>
    api.get<{ data: TrainingOption[] } | TrainingOption[]>('/api/admin/trainings/all')
      .then((r) => (Array.isArray(r.data) ? r.data : Array.isArray(r.data?.data) ? r.data.data : [])),
  modules: (trainingId: number) =>
    api.get<ModuleOption[]>('/api/admin/training-modules', { params: { training_id: trainingId } }).then((r) => r.data),

  generateQuestions: (moduleId: number, body: { count: number; bank: Bank; difficulty?: { easy: number; medium: number; hard: number }; instructions?: string }) =>
    api.post<{ data: GenerationRun }>(`/api/admin/training-modules/${moduleId}/ai-generate`, body, { timeout: 180000 }).then((r) => r.data.data),
  generateContent: (moduleId: number, body: { kind: 'lesson' | 'knowledge_checks'; lang?: string; count?: number; source_text?: string; instructions?: string }) =>
    api.post<{ data: { run: Pick<GenerationRun, 'id' | 'kind' | 'status' | 'error' | 'cost_usd'>; draft: ContentDraft | null } }>(
      `/api/admin/training-modules/${moduleId}/ai-generate-content`, body, { timeout: 180000 },
    ).then((r) => r.data.data),

  runs: (params: Params) => api.get<{ data: Paginated<GenerationRun> }>('/api/admin/ai/generation-runs', { params: clean(params) }).then((r) => r.data.data),
  run: (id: number) => api.get<{ data: GenerationRun }>(`/api/admin/ai/generation-runs/${id}`).then((r) => r.data.data),

  questions: (params: Params) => api.get<{ data: Paginated<ReviewQuestion> }>('/api/admin/question-review', { params: clean(params) }).then((r) => r.data.data),
  question: (id: number) => api.get<{ data: ReviewQuestion }>(`/api/admin/training-questions/${id}`).then((r) => r.data.data),
  editQuestion: (id: number, body: Record<string, unknown>) => api.put<{ data: ReviewQuestion }>(`/api/admin/training-questions/${id}`, body).then((r) => r.data.data),
  newVersion: (id: number, body: Record<string, unknown>) => api.post<{ data: ReviewQuestion }>(`/api/admin/training-questions/${id}/new-version`, body).then((r) => r.data.data),
  reviewQuestion: (id: number, decision: 'approve' | 'reject' | 'request_regeneration', comment?: string) =>
    api.post(`/api/admin/training-questions/${id}/review`, { decision, comment }, { timeout: 180000 }).then((r) => r.data.data),
  bulkReview: (ids: number[], decision: 'approve' | 'reject', comment?: string) =>
    api.post<{ data: { processed: number; failed: number; results: { id: number; ok: boolean; code?: string; message?: string }[] } }>(
      '/api/admin/question-review/bulk', { question_ids: ids, decision, comment },
    ).then((r) => r.data.data),
  publishQuestion: (id: number, comment?: string) => api.post(`/api/admin/training-questions/${id}/publish`, { comment }).then((r) => r.data.data),
  archiveQuestion: (id: number, comment: string) => api.post(`/api/admin/training-questions/${id}/archive`, { comment }).then((r) => r.data.data),
  publishApproved: (moduleId: number) =>
    api.post<{ data: { published_count: number } }>(`/api/admin/training-modules/${moduleId}/publish-approved`).then((r) => r.data.data),

  drafts: (params: Params) => api.get<{ data: Paginated<ContentDraft> }>('/api/admin/content-drafts', { params: clean(params) }).then((r) => r.data.data),
  draft: (id: number) => api.get<{ data: ContentDraft }>(`/api/admin/content-drafts/${id}`).then((r) => r.data.data),
  editDraft: (id: number, payload: LessonPayload | ChecksPayload, comment?: string) =>
    api.put<{ data: ContentDraft }>(`/api/admin/content-drafts/${id}`, { payload, comment }).then((r) => r.data.data),
  reviewDraft: (id: number, decision: 'approve' | 'reject' | 'request_regeneration', comment?: string) =>
    api.post(`/api/admin/content-drafts/${id}/review`, { decision, comment }, { timeout: 180000 }).then((r) => r.data.data),
  publishDraft: (id: number, comment?: string) => api.post(`/api/admin/content-drafts/${id}/publish`, { comment }).then((r) => r.data.data),

  providers: () => api.get<{ data: Provider[] }>('/api/admin/ai/providers').then((r) => r.data.data),
  updateProvider: (name: string, body: Record<string, unknown>) =>
    api.put<{ data: Provider }>(`/api/admin/ai/providers/${name}`, body).then((r) => r.data.data),
  usage: (month?: string) => api.get<{ data: Usage }>('/api/admin/ai/usage', { params: clean({ month }) }).then((r) => r.data.data),

  blueprint: (trainingId: number) => api.get<{ data: Blueprint | null }>(`/api/admin/trainings/${trainingId}/blueprint`).then((r) => r.data.data),
  updateBlueprint: (trainingId: number, body: Record<string, unknown>) =>
    api.put<{ data: Blueprint }>(`/api/admin/trainings/${trainingId}/blueprint`, body).then((r) => r.data.data),
  quizSettings: (trainingId: number) =>
    api.get<{ data: { questions_per_attempt: number | null; pass_mark: number; bank_sizes: { module_index: number; published_questions: number }[] } }>(
      `/api/admin/trainings/${trainingId}/module-quiz-settings`,
    ).then((r) => r.data.data),
  updateQuizSettings: (trainingId: number, body: { questions_per_attempt: number | null; pass_mark: number }) =>
    api.put(`/api/admin/trainings/${trainingId}/module-quiz-settings`, body).then((r) => r.data.data),
};
