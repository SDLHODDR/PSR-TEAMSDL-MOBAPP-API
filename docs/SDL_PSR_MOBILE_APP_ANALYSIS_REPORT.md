# SDL PSR Mobile App Analysis Report

**Analysis date:** 24 November 2026  
**Scope:** Flutter mobile application, PHP API, and the supplied `DayPlanModel` implementation.

## 1. Executive summary

SDL PSR is a field-force application for employee authentication, tour planning, route/customer work, day-plan execution, order capture, expenses, reporting, and non-field activities.

The Flutter app is substantially beyond the original static starter. It has API clients and services for the main business modules, secure token storage, Firebase Messaging setup, PDF invoice generation, Android and web targets, and automated widget/service tests. The PHP API provides authenticated employee-scoped access to Oracle-backed business data.

The implementation evidence is strong, but AI usage evidence is absent. The repositories do not contain provider telemetry, model names, token counters, prompt histories, or credit/billing exports. Consequently, model, token, and credit totals cannot be measured from the supplied source code.

## 2. Usage, model, token, and credit assessment

| Requested metric | Finding | Evidence/status |
|---|---|---|
| AI model used | Not recorded | No model/provider configuration or usage log found in either repository |
| Input tokens | Not available | No prompt/session export or token telemetry found |
| Output tokens | Not available | No prompt/session export or token telemetry found |
| Total tokens | Not computable | There is no usage dataset to aggregate |
| Credits/cost | Not available | No billing, credit, or provider invoice data found |
| Runtime AI functionality | None identified | The app is conventional Flutter/Dart plus PHP/Oracle; no runtime LLM integration was found |
| Development activity proxy | Git history only | Git records commits and code changes, not AI model usage |

If “sessions” means Codex/ChatGPT development sessions, the required session export or usage dashboard data must be supplied separately. Git history is not a substitute for token accounting.

## 3. Repository and implementation snapshot

### Flutter application

- Package: `sdl_psr_field_app`, version `1.0.0+1`.
- SDK constraint: Dart `>=3.3.0 <4.0.0`.
- 49 Dart files and approximately 11,227 Dart source lines.
- 12 Dart test files and approximately 848 test lines.
- Targets include Android and web.
- Main dependencies: `http`, `flutter_secure_storage`, `provider`, `firebase_core`, `firebase_messaging`, `pdf`, and `printing`.
- Static JSON fixtures remain in `assets/data/`; the README still describes the original starter, so documentation lags behind the current API-integrated implementation.

### PHP API/backend

- 46 PHP files across `app/` and `framework/`, approximately 7,426 PHP lines.
- 13 models and 13 controllers.
- Oracle database access through the project database abstraction.
- JWT-based authentication and employee-access middleware.
- 44 router declarations are present in the active API route file, including health, authentication, and business endpoints.

### Git activity observed

The two repositories show coordinated development from 2–21 November 2026:

| Date | Flutter milestone | PHP milestone |
|---|---|---|
| 2 Nov | Initial commit | Initial commit |
| 9 Nov | App changes and JWT setup | JWT setup and related changes |
| 12 Nov | Non-field activity and price list | Non-field activity and price list API |
| 13 Nov | POB/SOB integration | POB/SOB API |
| 17 Nov | Dashboard, POB/SOB development | SMS gateway integration |
| 20 Nov | Large integration changes | Large backend changes |
| 21 Nov | Production build readiness | Latest PHP changes |

Git commit volume indicates rapid feature integration, but it does not identify which changes were authored manually or with an AI model.

## 4. Implemented mobile functionality

| Area | Observed implementation |
|---|---|
| Authentication | Login screen, API authentication service, bearer-token client, secure token storage, auth events, employee context |
| Dashboard/home | Dashboard data model/service and home shell |
| Tour planning | Monthly tour-plan listing, route/activity selection, draft and submit flows |
| Day plan/field work | Day-plan service, field-work page, delayed reporting, listed/unlisted customer handling, customer activities |
| Routes | Route listing, route details, customer profile/update, consent OTP flow |
| POB/SOB orders | Order listing, order form, order details, product/customer options, confirmation, PDF invoice support |
| Price list | Price-list service and screen |
| Non-field activity | Listing, options, and submission form |
| Expenses | Monthly expense listing, month selection, expense form and submission states |
| Reports | Monthly and daily report services/pages and route-day detail navigation |
| Notifications | Firebase Core and Firebase Messaging setup, plus an FCM service |
| SMS/consent testing | Dedicated SMS test page and widget test for consent OTP behavior |
| UI/platform setup | Splash screen, SDL branding assets, Android configuration, web manifest, shared theme |

## 5. Backend/API functionality

The active routes cover:

- Health and database health checks.
- Login, logout, and current authenticated employee.
- Dashboard, expenses, monthly/daily reports, price list.
- Tour-plan activities, routes, listing, draft save, and submit.
- Day-plan loading/options, draft save, delayed-reporting request, route visits, unlisted customers, customer activities, deletion, and submit.
- Route/customer listing, customer profile update, consent OTP request, and OTP verification.
- POB/SOB options, order draft save, order read, and order confirmation.
- Non-field activity options, listing, and save.

## 6. DayPlanModel analysis

The supplied [DayPlanModel.php](../app/Models/DayPlanModel.php) is the main server-side workflow model for day-plan execution. Its public operations are:

1. `load()` — loads an employee/date plan, route context, selected listed and unlisted customers, and supporting options.
2. `options()` — supplies start towns, customer types, qualifications, and related choices.
3. `listedCustomersForRoute()` — returns active route customers and selection state.
4. `saveDraft()` — creates or updates a day plan, validates date/town/remarks, resolves the employee division, and persists the plan transactionally.
5. `saveOpenRequest()` — creates a delayed-reporting request and manager authorization task.
6. `addListedCustomers()` — validates route membership and inserts or updates day-plan visit rows.
7. `deleteListedCustomerForEmployee()` — removes a listed customer and its related activity records.
8. `addUnlistedCustomer()` — validates and stores an unlisted customer against the plan.
9. `customerActivity()` — reads detailing, sample, POB/SOB, or availability activity data.
10. `saveCustomerActivity()` — persists customer activity and product quantities/rates.
11. `submit()` — finalizes the day plan after editability and workflow validation.

Important business rules visible in the model include:

- Future dates are rejected for day plans.
- Delayed-reporting requests must target a previous date.
- Remarks are required and capped at 500 characters.
- Selected towns, routes, customer types, and products are checked against active employee/division data.
- Listed and unlisted customers use separate Oracle tables and activity tables.
- Activities supported are detailing, sample, POB, SOB, and availability, with availability restricted to the supported customer type.
- Database writes use transactions and employee ownership checks.
- Activity deletion removes dependent records before removing the day-plan detail row.

## 7. Testing and quality observations

Positive evidence:

- Service/model tests exist for dashboard, employee context, expenses, non-field activity, POB/SOB, price list, reports, and tour plans.
- Widget tests cover expenses, POB/SOB order forms, and SMS consent behavior.
- The app contains a clear API/core/services/views separation.
- The backend uses validation, transactions, authentication middleware, employee access checks, and structured API error responses.

Follow-up items:

- Run the full Flutter test suite and static analysis on the current checkout before release.
- Refresh the Flutter README so it describes the current API-backed architecture rather than only the JSON starter.
- Confirm the production API base URL and remove or isolate demo/mock data from production builds.
- Verify Firebase configuration, Android signing, notification permissions, and release build configuration.
- Add endpoint/integration coverage for day-plan submission, activity persistence, delayed reporting, and authentication expiry.
- Review the JWT/logout behavior documented by the backend: the initial-release documentation states that issued JWTs remain valid until expiry after client-side logout.

## 8. Overall assessment

The project has a working vertical slice from Flutter UI through authenticated PHP API to Oracle-backed business workflows. The most mature functional areas are field execution, route/customer work, tour planning, POB/SOB, reporting, expenses, and non-field activity. The main reporting gap is not application functionality; it is the absence of development-session telemetry needed to calculate AI model usage, token consumption, and credits.

## 9. Evidence links

- Flutter source: [D:\projects\psr-mobiapp](D:/projects/psr-mobiapp)
- Backend source: [D:\projects\mobieapp_psr](D:/projects/mobieapp_psr)
- Day-plan model: [DayPlanModel.php](../app/Models/DayPlanModel.php)
- API routes: [api_v1.php](../app/Routes/api_v1.php)
- Day-plan API contract: [DAY_PLANS_API.md](DAY_PLANS_API.md)
- Monthly reports API contract: [MONTHLY_REPORTS_API.md](MONTHLY_REPORTS_API.md)
- Flutter package setup: [pubspec.yaml](../../psr-mobiapp/pubspec.yaml)
- Flutter tests: [test/](../../psr-mobiapp/test)
