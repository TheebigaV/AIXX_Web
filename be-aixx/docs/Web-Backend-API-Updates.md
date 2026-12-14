# Web backend API updates

Branch: `feature/web-backend-apis` · Date: 14 Dec 2026

All new endpoints are under `/api`. **The mobile API is unchanged:** `routes/mobile.php` and
`app/Http/Controllers/Api/Mobile/*` were not touched, and all 178 mobile routes keep the same
URI, controller and middleware. No existing route was removed.

The web uses the **same learner APIs as mobile** (`routes/mobile.php`): log in with
`POST /api/auth/login` and send `Authorization: Bearer <token>`. CSRF is not needed for them (fixed in #36).

---

## 1. Web learner login (`POST /api/student/login`): new fields

Old fields are unchanged (`token` is still the uuid). New fields:

| Field | Value |
|---|---|
| `access_token` | Sanctum bearer token for the learner APIs, **only if the email is verified**, else `null` |
| `token_type` | `"Bearer"` or `null` |
| `requires_verification` | `true` when the email is not verified. Verify with `POST /api/auth/resend-otp` + `POST /api/auth/verify-otp`, then log in again |

Same rule as mobile `POST /api/auth/login`: unverified accounts get no token.
The certificate-portal logins (`certificate/login`, `register-or-login`) do **not** get a token, because they
only check email + registration ID (no password).

## 2. Routes the web already called that were missing (no more 404s)

| Method | Endpoint | Used by (fe-aixx) | Notes |
|---|---|---|---|
| GET | `/api/products/all` | `lib/public/products.ts` | Active products, `{ data: [...] }` (same item format as `/api/products`) |
| GET | `/api/products/random/{count}` | `lib/public/products.ts` | Up to `count` random active products (max 50) |
| GET | `/api/projects` | `lib/public/projects.ts` | Active projects, paginated (`?per_page=`) |
| GET | `/api/projects/all` | `lib/public/projects.ts` | All active projects |
| GET | `/api/projects/random/{count}` | `lib/public/projects.ts` | Random active projects (max 50) |
| GET | `/api/projects/{slug}/by-slug` | `lib/public/projects.ts` | One active project |
| GET | `/api/projects/{id}` | `lib/public/projects.ts` | One active project by id |
| GET | `/api/banners/{id}` | `lib/public/banners.ts` | One active banner (404 if inactive) |
| GET | `/api/categories/{id}` | `lib/public/categories.ts` | One active category by id (`categories/{slug}/by-slug` still works) |
| GET | `/api/certificate/course-details?registration_id=&course_id=` | `services/studentService.ts` | One course in the same format as `certificate/my-courses`. No `course_id` → first course. 400 without `registration_id`/`token`, 404 if not found |
| GET | `/api/admin/products/all` | `lib/products.ts` | All products, no pagination |
| DELETE | `/api/admin/products/{productId}/images/{imageId}` | `lib/products.ts` | Deletes one image of that product only (404 if the image belongs to another product) |
| GET/POST | `/api/admin/projects` | `components/projects/*` | List (paginated) / create |
| GET | `/api/admin/projects/all` | `lib/projects.ts` | All projects incl. inactive |
| GET/PUT/DELETE | `/api/admin/projects/{id}` | `components/projects/*` | Show / update / delete |
| DELETE | `/api/admin/projects/{projectId}/images/{imageId}` | `lib/projects.ts` | Deletes one image of that project only |

Admin projects need the `projects-viewany/view/create/update/delete` permissions (Super Admin gets them).
Before this change those permissions did not exist and the policy crashed, which is why these routes were never switched on.

## 3. New endpoints

| Method | Endpoint | Auth | Response |
|---|---|---|---|
| GET | `/api/admin/certificates` | admin + `admin-certificates` | Issued certificates. Filters: `search` (name, email, registration ID, token), `training_id`, `status=active\|revoked`, `per_page`. Item: `id, student{id,full_name,email,registration_id}, training{id,name,slug}, score, certificate_token, verify_url, issued_at, revoked_at, status` + `meta` |
| GET | `/api/me/payments` | learner bearer token | The learner's own payments: `id, provider, reference, event_type, amount, currency, status, created_at` + `meta`. The raw provider payload is never returned |

`/api/me/payments` lives in the new `routes/learner-web.php` (same bearer-token rules as mobile, so `routes/mobile.php` stays unchanged).

## 4. Admin permissions (security)

These admin areas had **no permission check**: any logged-in admin could call them. They now need a permission.
Without it they return **403** `{ "message": "You do not have permission to do this.", "required_permission": "..." }`.

| Permission | Endpoints |
|---|---|
| `admin-students` | `admin/students` |
| `admin-tenants` | `admin/tenants/*` |
| `admin-ambassadors` | `admin/ambassadors/*` (status, commission, payout) |
| `admin-question-library` | `admin/course-cms/questions/*` |
| `admin-contributors` | `admin/contributors/*` |
| `admin-certificates` | `admin/certificates`, `admin/certificate/issue`, `admin/certificate/{id}/revoke` |
| `admin-learning-assignments` | `admin/learning-assignments/*` |
| `admin-institutions` | `admin/institutions/*` |
| `admin-payments` | `admin/payments` |
| `admin-analytics` | `admin/analytics/funnel` |

- **Super Admin** gets all of them automatically (migration).
- Not changed: the endpoints the current admin screens use (trainings, products, banners, Module Creator, blueprint, quiz settings, module content…). None of the restricted areas has an admin screen yet.
- Frontend: hide menu items/buttons for admins without the permission, and show the 403 message.

## 5. Deploy

```
php artisan migrate
```

Migration `2026_12_14_000001_create_admin_area_permissions` creates the permissions above and gives them to the Super Admin role.
Admins **without** Super Admin need the permissions given to their role (Admin → Roles) to use those areas.

## 6. Not done (needs a decision first)

| Item | Why not |
|---|---|
| Payment checkout (start a payment) | Needs the MariBank checkout API details (endpoint, keys, redirect flow). Only the webhook exists today |
| In-app notifications | Nothing creates in-app notifications yet. Endpoints would always return an empty list. Needs a decision on which events notify learners |
| Protecting `courses/{slug}/start`, `/progress`, `/modules/{i}/submit-quiz` | They work with `?token=` and no login today. Adding auth could break current callers, and you asked not to break any API. Retire them once the web uses the curriculum/quiz APIs |

## 7. Tests

- New `tests/Feature/WebBackendApisTest.php` (11 tests): login token rules, every new route, inactive items hidden, image delete only for own images, certificates filters, 403 without permission / allowed for Super Admin, learner sees only own payments.
- Updated two tests to give the admin the new permission they now need (`AdminCurriculumTest`, `InstitutionPlatformTest`).
