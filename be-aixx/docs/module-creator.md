# Module Creator (AI-assisted curriculum development)

A built-in admin feature for every course. An admin picks a module and asks the AI for questions
(module quiz bank or the separate certification bank), lesson content or knowledge checks; the AI
drafts them from that module's own curriculum content; nothing reaches learners until two
independent SMEs, the EduTech Curriculum Specialist (ECS) and content release have approved it.

Admin screens: **Module Creator** in the admin sidebar (`fe-aixx/src/app/admin/module-creator`):
Generate with AI, Question Review (tick-box bulk review), Lesson Drafts, AI Runs, Assessment Settings
(module quiz rules + certification blueprint) and AI Providers & Usage.

## Flow

```
generate (draft, sme1) ─► SME level 1 ─► SME level 2 ─► ECS ─► approved (release) ─► publish ─► published
        ▲                    │ reject / edit / request regeneration at any stage
        └── edit or regeneration restarts review at SME level 1 ◄──┘
```

- **Draft only.** AI output is saved as `status: draft`, `review_stage: sme1`, `source: ai`. Learners only
  ever get `published` questions (module quizzes, certification pool, legacy quiz endpoints).
- **Independent approvals.** Within one review cycle each approval must come from a different person
  (`409 independent_review_required`). An edit or regeneration starts a new cycle, so every approval
  applies to the final wording.
- **Versions after publication.** Published questions cannot be edited in place (learner attempts
  reference them). `new-version` creates version N+1 as a draft that goes through full review; the
  published version stays live until the new one is released, then it is archived (`superseded`).
  Learners' past results keep showing the wording they answered. Published questions can also be
  archived (withdrawn) with a reason.
- **Module editor is safe.** The older *Courses → Modules & Assessments* editor now syncs questions by id:
  answered questions become new versions instead of being overwritten, removed answered questions are
  archived instead of deleted, and questions under governed review are never touched (reported as skipped).
- **Full trail.** Every action (generated, approve, reject, edit with field-level changes,
  request_regeneration, regenerated, publish, archive) is stored in `question_reviews`.

## What the AI must return (otherwise the item is rejected and listed on the run)

Question text; exactly four distinct options A-D; one correct answer; an explanation of the correct
answer; an explanation for **every** option; a competency tag; difficulty `easy | medium | hard`; and at
least one reference. References are **verifiable by construction**: they must use the course's
curriculum title and one of the section labels supplied in the prompt (module title or a lesson card
heading). Duplicates of existing questions are rejected.

## Certification bank and blueprint

- `training_questions.bank`: `module` (module quizzes) or `certification` (final exam only). Module quizzes
  only ever use the module bank.
- Blueprint `question_source`: `module_bank` (default, Level 1 pilot) or `certification_bank`.
- Blueprint `group_by`: `module` (topics keyed by `module_index`) or `competency` (topics keyed by
  `competency_tag`; an optional `competency_area` per topic feeds the learner competency profile).
- Generate certification questions with `"bank": "certification"`, or import them with
  `curriculum:import-mcqs file.csv --bank=certification [--status=draft]`.

## Lesson content and knowledge checks

`POST training-modules/{id}/ai-generate-content` with `kind: lesson | knowledge_checks` drafts a full lesson
package (objectives, terminology, lesson cards incl. a mandatory operational-boundary warning card,
scenarios, summary) or knowledge checks, in any language (`lang`). The AI uses the module's existing
material plus optional `source_text` (required for a module with no material yet). Drafts follow the same
review workflow; publishing writes them into the live module (uploaded scenario images are kept).

## Permissions and roles

Run `php artisan db:seed --class=CurriculumGovernanceSeeder` (also part of `DatabaseSeeder` and the
`php artisan app:setup-permissions` command, which gives Super Admin everything; add
`--email=<admin>` to make that admin Super Admin).

| Permission | Allows | Role |
|---|---|---|
| `ai-generate` | Generate drafts, view runs and the review queue | Curriculum Developer, AI Administrator |
| `curriculum-review-sme` | SME level 1 and level 2 decisions, edit, request regeneration | SME Reviewer |
| `curriculum-review-ecs` | ECS decision, edit, request regeneration | EduTech Curriculum Specialist |
| `curriculum-publish` | Publish approved questions, archive published ones | Content Release Admin |
| `ai-manage` | Providers, API keys, prices, budgets, usage | AI Administrator |

Refusals return `403 {code: "forbidden", required_permission}`.

## AI providers (central control)

- Gemini is integrated (`App\Services\Ai\GeminiDriver`). Adding OpenAI or Claude = one class
  implementing `App\Services\Ai\AiDriver` + an entry in `config/ai.php`; nothing else changes.
- Keys: set by the AI administrator (stored encrypted, never returned; the API shows only the last 4
  characters) or from `.env` (`GEMINI_API_KEY`). Keys are sent in a header, never in URLs or logs.
- Each provider has model, enabled flag, default flag, USD price per 1M input/output tokens and an
  optional monthly budget. Generation is refused with `ai_budget_exceeded`, `ai_provider_disabled`
  or `ai_key_missing` when applicable. Provider changes are written to the activity log (without the key).
- Every run records provider, model, prompt version, tokens, cost, requester, and rejected items.

`.env`:
```
GEMINI_API_KEY=...
GEMINI_MODEL=gemini-2.5-flash   # optional
QUEUE_CONNECTION=database       # generation runs in the background: keep `php artisan queue:work` running
```

## Endpoints (all under `/api/admin`, Sanctum admin token)

| Method & path | Permission | Purpose |
|---|---|---|
| `GET module-creator/capabilities` | any admin | The caller's permissions and which stages they can act on |
| `POST training-modules/{id}/ai-generate` | ai-generate | `{count 1-20, difficulty?: {easy, medium, hard} (sums to count), instructions?, provider?}` → `202` run |
| `GET ai/generation-runs?training_id=&module_id=&status=&kind=` | ai-generate / ai-manage | Run history |
| `GET ai/generation-runs/{id}` | ai-generate / ai-manage | Run detail, created questions, rejected items with reasons |
| `GET question-review?training_id=&module_id=&status=&stage=&source=&run_id=&mine=1` | any reviewer | Review queue (default statuses draft, in_review, approved); each item has `allowed_actions` |
| `GET training-questions/{id}` | any reviewer | Question + `review_trail` |
| `PUT training-questions/{id}` | SME / ECS | Edit `question, options, correct_answer, explanation, option_explanations, competency_tag, difficulty, references, comment` |
| `POST training-questions/{id}/review` | stage permission | `{decision: approve | reject | request_regeneration, comment}`; reject and regeneration need a comment; regeneration → `202` |
| `POST question-review/bulk` | stage permission | Tick-box review: `{question_ids[], decision: approve | reject, comment}` → per-question results |
| `POST training-questions/{id}/publish` | curriculum-publish | Release one approved question |
| `POST training-modules/{id}/publish-approved` | curriculum-publish | Release every approved question of a module |
| `POST training-questions/{id}/new-version` | SME / ECS | Draft version N+1 of a published question (same body as PUT) |
| `POST training-modules/{id}/ai-generate-content` | ai-generate | `{kind: lesson | knowledge_checks, lang?, count?, source_text?, instructions?, provider?}` → `202` |
| `GET content-drafts?training_id=&module_id=&kind=&status=&lang=` | any reviewer | Lesson/knowledge-check drafts |
| `GET content-drafts/{id}` | any reviewer | Draft payload, `current_live` content, trail, allowed actions |
| `PUT content-drafts/{id}` | SME / ECS | `{payload, comment}`; validated; restarts review |
| `POST content-drafts/{id}/review` | stage permission | Same decisions as questions |
| `POST content-drafts/{id}/publish` | curriculum-publish | Release into the live module |
| `POST training-questions/{id}/archive` | curriculum-publish | Withdraw a published question (`comment` required) |
| `GET ai/providers` / `PUT ai/providers/{name}` | ai-manage | Provider settings: `model, api_key (null clears), base_url, is_enabled, is_default, input_cost_per_million, output_cost_per_million, monthly_budget_usd, settings.temperature` |
| `GET ai/usage?month=YYYY-MM` | ai-manage | Runs, questions, tokens and cost per provider and per requester |

Error codes: `forbidden`, `not_in_review`, `independent_review_required`, `use_publish`, `not_approved`,
`not_published`, `question_locked`, `comment_required`, `regeneration_pending`, `ai_provider_unknown`,
`ai_provider_disabled`, `ai_provider_unavailable`, `ai_key_missing`, `ai_budget_exceeded`,
`version_in_progress`, `source_required`, `invalid_payload`.

## CSV import

`curriculum:import-mcqs --status=draft` puts new questions into the same workflow at SME level 1;
`--status=published` (default) keeps the existing behaviour for already-approved banks.

## Next steps (not built yet)

Further AI providers (OpenAI, Claude: one driver class each), and the mobile app moving to the module
quiz attempt endpoints.
