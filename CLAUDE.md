# SapinSolidaire - Agent Context Guide

## Mission And Product Scope

SapinSolidaire is a Laravel + Livewire application used by a charity workflow around holiday gift distribution.

Main actors:

- Families: request help via tokenized email link.
- Family validators: verify household eligibility.
- Validators: validate/reject children and requests.
- Organizers: generate labels, monitor lifecycle, send confirmations.
- Reception staff: mark gifts received and delivered.
- Admins: manage seasons, users/roles, settings, duplicate cleanup, dev tools.

Core lifecycle:

1. Family receives email token and submits/updates request.
2. Admin-side validation queues process family and child statuses.
3. Validated children get printable labels; the family number and child codes are given at print time.
4. Reception marks gifts as received.
5. Delivery marks gifts as given.
6. Confirmation emails are sent using assigned pickup slots.

## Tech Stack

- PHP 8.4+
- Laravel 13
- Livewire 4 (class-based components)
- Flux UI for auth/settings pages
- Tailwind CSS v4 via resources/css/app.css
- Vite 8
- Pest 5 test suite
- Laravel Fortify (auth + two-factor)
- barryvdh/laravel-dompdf (PDF generation)
- giggsey/libphonenumber-for-php (Swiss phone validation)

## Project Structure

High-value directories:

- app/Livewire/Family: public flow components (email entry + token form)
- app/Livewire/Admin: admin console features
- app/Livewire/Admin/Concerns: shared validation/rejection/duplicate logic
- app/Models: domain models (UUID PKs)
- app/Services: business services (season status, slot assignment, address/phone validation, duplicate detection)
- app/Mail: outgoing emails for access links, correction/rejection, confirmation
- routes/web.php: public + admin routes and role middleware
- routes/settings.php: profile/password/appearance/2FA routes
- database/migrations: full schema history and business-related schema evolution
- resources/views/livewire: paired views for Livewire components
- resources/views/pdf: label/monitoring PDF templates
- tests/Feature: auth, settings, family flow, model logic, validation behavior

## Runtime Commands

Development:

- composer run dev (serve + queue listener + vite)

Quality:

- composer lint
- composer test:lint
- composer test

Setup:

- composer run setup

## Authentication, Roles, And Access

Role constants are defined in app/Models/Role.php.

Roles:

- visitor
- validator
- validateFamily
- organizer
- reception
- admin

Middleware aliases are registered in bootstrap/app.php:

- role -> CheckRole
- any.role -> CheckAnyRole
- (global, no alias) EnsureSiteUnlocked: lock between two seasons, SITE_LOCKED in .env (config app.site_locked, SeasonService::isSiteLocked()). Always wins, even over an active season (getCurrentStatus() then ignores it). Only GET / HEAD of its ALLOWED_PATHS are served (home, scripts, /up); /cadeau/* redirects to home, everything else is 404 (admin, login, settings, Livewire updates), new routes included. Files of public/ (server-diag.php) and artisan commands / queue are not affected
- (global, no alias) AddSecurityHeaders: security headers of every response (a header already set by a page is kept; HSTS on https only, HSTS_MAX_AGE), and on HTML pages the Content-Security-Policy built by App\Services\ContentSecurityPolicy. Inline <script> and on...="" attributes are blocked: put JavaScript in resources/js, use Alpine / wire:confirm (an onclick confirm would be skipped silently and the action run). A new external resource (font, image, script) must be added to the policy. The browser suite fails when the policy blocks something (BrowserSession::assertNothingBlocked, after each step and before leaving a page)
- not.production -> BlockInProduction (404 when APP_ENV=production, whatever the role; for development pages)

Access patterns:

- /admin guarded by auth.
- Feature-level pages guarded by role and any.role middleware.
- Visitors with no operational roles are redirected to dashboard route.
- CheckRole, CheckAnyRole and BlockInProduction (and RequireSecondFactor) are Livewire persistent middleware (AppServiceProvider): they are re-checked on every Livewire action, not only on page load.
- Never trust IDs or values sent by the browser: mark state that must not change #[Locked] and act on server-side state (e.g. FamilyValidation rejects only $currentRequest).

Fortify behavior:

- No public registration. Accounts are created from an admin invitation (UserInvitationService, UserManagement page, /invitation/{token}): email and roles come from the invitation, token stored hashed, single use, UserInvitation::VALIDITY_DAYS (7) days, resend replaces the link, revoke deletes it.
- First admin: php artisan users:create-admin (refused once an admin exists).
- The last admin cannot lose the admin role nor delete the account: wrap any such change in User::withoutLosingLastAdmin().
- Login, two-factor and passkeys are rate limited.
- Second factor required for Role::SECOND_FACTOR_ROLES (admin, organizer): RequireSecondFactor (web group + Livewire persistent middleware) opens the site only if the session proved a passkey or a 2FA code (App\Services\SecondFactor, session key set by the MarkSecondFactorVerified listener), never because the account merely has one. Without any: only the setup pages (/double-authentification); with one not proved (password only, remember me): only /double-authentification/confirmer, not the settings (a stolen password could add a passkey). New pages are closed by default; the open routes are the constants of the middleware. Lost device: php artisan users:reset-second-factor {email}, which also logs the user out everywhere whatever the session driver (App\Services\UserSessions: users.session_version compared with the session by EnsureSessionNotRevoked, web group). Tests: $this->actingAsVerified($user) for HTTP requests as admin / organizer (Livewire::test() does not need it); StaffActor::login() handles it in browser tests.
- 2FA codes come from an authenticator app (Fortify) or by email (App\Services\EmailCodes, users.email_code_confirmed_at, both can be enabled; User::usesCodes()). Email code: 6 digits, 10 minutes, single use, hash kept in the session (only works in the browser that asked), 5 wrong attempts per code and 5 codes per 15 minutes per user, EmailCodeMail encrypted in the queue and NotArchived; needs the queue worker. Login step after the password: App\Actions\Fortify\RedirectToSecondFactorCode (app page of Fortify when enabled, else /connexion/code-email, EmailCodeLoginController).
- Trusted devices (App\Services\TrustedDevices, TrustedDevice): any second factor proved (app, recovery or email code, passkey used or added) makes the browser trusted for that user only if "remember me" was checked at login (trustIfRemembered(), never trust() directly), no code nor passkey asked for VALIDITY_DAYS (90) days after each login, also after "remember me" (RequireSecondFactor). Cookie per user with a random token, only its hash stored. Listed and forgotten on /settings/two-factor and /settings/passkeys; all forgotten on a password change or reset (call forgetAll() wherever a password is changed), users:reset-second-factor, and when no second factor is left (forgetUnlessSecondFactorRemains()). Expired ones deleted by tokens:clean.
- Logins and role changes are recorded in AdminActionLog (ACTION_USER_LOGIN, ACTION_USER_ROLES_CHANGED). App\Services\UserLoginLog: method + IP of each login (RecordUserLogin listener on Login; the method is set earlier in the same request with useMethod(), default password), and the passkey confirmation of a session opened with less. Roles: logged by UserManagement from the changes returned by User::syncRoles(), in the same transaction. Failed logins are not recorded.
- Passkeys (Fortify feature + laravel/passkeys, User implements PasskeyUser): list on /settings/passkeys, add / remove through the Fortify routes (password.confirm), login button on the login page. JS: resources/js/passkeys.js (Alpine passkeyLogin / passkeyRegistration, library loaded on click), errors shown by x-passkey-error. A passkey login skips the TOTP challenge (the device verifies PIN / biometrics). Bound to the host of APP_URL. passkeys table has an integer key (package model). Tests use Tests\Support\FakeAuthenticator; the browser suite cannot test them (needs a virtual authenticator).

## Route Map

Public:

- / -> Family Home (request link form)
- /cadeau/{token} -> GiftRequestForm
- /invitation/{token} -> AcceptInvitationController (staff account creation, guests only)

Admin modules under /admin:

- Dashboard
- FamilyValidation
- Validation
- Reminders (/admin/relances)
- LabelGeneration
- GiftReception
- GiftDelivery
- ChildrenMonitoring
- SendConfirmations
- FamilyManagement
- RegistrationFunnelStats
- Statistics (/admin/statistiques)
- FamilyDuplicates
- SeasonManagement
- UserManagement
- SettingsManagement
- TextsManagement
- ValidationMessageTemplates
- DevTools
- CssShowcase

Special admin file routes:

- proof_of_habitation response (local disk): active season only, 404 otherwise whatever the role
- generated PDF download (local disk)

## Domain Models And State Machines

GiftRequest:

- Status: pending, validated, rejected, rejected_final
- Linked to Family + Season, optional PickupSlot
- Holds family_number, proof path, slot_start/end datetime
- Mutation helper: setStatus(status, optional comment)
- statusLabels() (French labels), status_label / status_badge_class accessors: App\Models\Concerns\HasStatusBadge, shared with Child (Child adds its print statuses)

Child:

- Status: pending, validated, rejected, rejected_final, printed, received, given
- Gender: boy, girl, unspecified
- Code format: prefix + padded family_number + / + child_number
- Printed card (printed, received, given = GiftRequest::PRINTED_CHILD_STATUSES): frozen for the family (canModify) and for the decisions (family correction request and reset skip it via hasPrintedCard() / withoutPrintedCard()); only reception (printed -> received), delivery (received -> given), the admin step back on ChildrenMonitoring (given -> received -> printed), the label reset in LabelGeneration and a final rejection change it
- Final rejection of a family (FamilyValidation final refusal, FamilyManagement exclusion): GiftRequest::rejectFinally() excludes the family and releaseFinalRejection() finally rejects every child whatever its status (printed cards included, the labels are destroyed) and frees child numbers, codes, family number and pickup slot: the next print reuses the numbers, no gap. Lock order: Season::lockForNumbering() first (as LabelGeneration), then family / request, then children, otherwise a rejection during a print deadlocks. Before confirming, the FamilyValidation final refusal modal and the FamilyManagement exclusion show x-admin.printed-cards-warning (children with a printed card, GiftRequest::childrenWithPrintedCard()). Command gift-requests:release-final-rejections [--dry-run] applies it to requests of the active season finally rejected before this rule (logged as AdminActionLog::ACTION_FINAL_REJECTION_RELEASED)
- Distribution safety net: GiftRequest::inDistribution($season) / Child::inDistribution($season) (request not finally rejected) and GiftRequest::withReceivedGifts($season) (delivery) / GiftRequest::withGiftsToPickUp($season) (slot assignment and confirmation emails) filter reception, delivery, setup listing PDF, slot assignment and confirmation emails; Child::transitionInSeason (reception printed -> received, delivery received -> given) uses it under a child row lock, so a final rejection committed in the meantime is never overwritten
- assignChildNumberAndCode() (called only by LabelGeneration) gives the child the smallest free child number of its request and the family its number (GiftRequest::assignFamilyNumber(): smallest free number of the season, Season lock). Gaps are filled (NumberSequence::firstFree) and an assigned number never changes (reprint keeps the code); only a code prefix/padding change rewrites the code string

Season:

- Defines request window and optional modification deadline
- Optional max_gifts limit: countedGiftsCount() counts children of the season in every status except rejected/rejected_final; hasReachedMaxGifts()
- Scheduling settings: family_limit_per_slot, slot_duration_minutes, responsible contact

Setting:

- Cached key/value configuration with helpers for domain settings
- Max consecutive years: 0 disables the limit (isConsecutiveYearsLimitEnabled(); Family::hasReachedConsecutiveYearsLimit() returns false, the form skips the condition), otherwise 2-10
- Controls city whitelist, max ages/years, text blocks, code format, proof requirement, PDF style, validation templates, registration block
- Customizable family-facing texts (pages + emails) are registered in App\Services\CustomText: each text is a Setting key with a default used when the stored value is empty, and {placeholders} ({site} always available) replaced by CustomText::get(). Add new customizable texts there; they appear automatically on the TextsManagement page

Other models:

- EmailToken: access token for family form, valid EmailToken::VALIDITY_DAYS (4) days; createForEmail() keeps a still valid token (same link, validity restarted from now) and replaces only expired ones
- PickupSlot: pickup windows
- GeneratedPdf: generated label export history
- User/Role: many-to-many permissions

## Main Business Workflows

### Family request flow

1. Family submits email on Home component.
2. EmailToken is created and AccessLinkMail is queued.
3. GiftRequestForm validates token and active season.
4. Existing family/request data is loaded if present.
5. Address and phone are validated (Swiss services/libs).
6. Request/children are created or updated. A validated request goes back to pending (FamilyValidation) only when family data or the proof changed; an unchanged validated child keeps its status, other modifiable children go back to pending (Validation queue).
7. Optional proof of habitation upload is stored on local disk.

### Validation flow

FamilyValidation:

- Queue of pending family requests ordered by updated_at.
- Cache locks prevent two admins validating same request simultaneously.
- Can validate, reject, or final-reject with comment templates.
- Only page where the family is decided (with duplicate check); no number is assigned here.

Validation (gift validation):

- Only lists validated requests that still have pending children; no family decision.
- Decides pending children only (validate, correction, final refusal); other children are left untouched.
- Children may be left pending (e.g. a correction for one child only, at least one decision required): the request is touched and goes to the end of the queue, staying there while it has pending children.
- Uses DB transaction and row-level locks for consistency; skips a request sent back to pending in the meantime.
- Sends correction emails from the shared SendsRejectionEmail concern (childRejectionComment() / combineRejectionComments() build the email comment, reused by Reminders).

### Label and distribution flow

- LabelGeneration selects validated children of validated requests (Child::readyToPrint), in a transaction under a Season lock gives them their code (and the family its number) and marks them printed, generates PDF (label or grid style), stores file and DB trace.
- GiftReception marks printed children as received by family number keypad flow.
- GiftDelivery marks received children as given by family search.

### Confirmation flow

- SendConfirmations lists the families with gifts to pick up: children printed or received (GiftRequest::PICKUP_CHILD_STATUSES, scope withGiftsToPickUp); a printed gift not yet marked received is considered received.
- SendConfirmations auto-assigns pickup sub-slots via SlotAssignmentService (same families, taken in random order; sub-slots filled from the earliest up to the family limit; recalculation reshuffles every family; it is hidden and refused once a confirmation email was sent in the season, Season::hasSentConfirmationEmails()).
- Capacity summary compares available sub-slots vs families needing slots.
- Queues GiftReceivedMail and stamps confirmation_email_sent_at.

### Duplicate management flow

- FamilyDuplicateService computes similarity scores across families.
- FamilyDuplicates component runs scan on demand, caches pairs, supports merge with field-level overrides.
- "Ignorer" stores the pair (FamilyDuplicateDismissal, order-independent, deleted with either family): findDuplicates skips it in every later scan. Only a pair of the current scan results can be dismissed. The "Paires ignorées" section of the page lists them; "Restaurer" deletes the dismissal and puts the pair back in the current results when it still reaches the threshold.
- Merge reattaches or consolidates gift requests/children per season. Every merge is logged as AdminActionLog::ACTION_FAMILY_MERGED (both families before the merge, fields taken from the removed one).
- Exclusion on merge: never carried over silently. The dialog shows each family's exclusion (date, reason) and request statuses; "Exclusion" is a field-level choice (FamilyDuplicateService::EXCLUSION_FIELD, default: kept family's state). The active-season request then follows the merged family's state (alignActiveRequestWithExclusion): excluded -> rejectFinally (exclusion date kept, x-admin.printed-cards-warning shown before), not excluded with a finally rejected request -> GiftRequest::reopenWithChildren() (as "Lever l'exclusion"); logged in AdminActionLog. Command families:lift-exclusions-with-active-request [--dry-run] lifts the exclusion of families excluded while their active-season request is not finally rejected (state left by the former silent carry-over).

## Services Overview

- SeasonService: current season status + overlap checks + getRegistrationClosedMessage() (closed when admin block setting is on or modification_deadline passed; new families blocked, registered families see their request read-only; once modification_deadline has passed, Home also hides the access link form and sendLink refuses requests, even if the admin block is on too). When the season max_gifts is reached, only families without a request this season are blocked; registered families keep editing but cannot add children (getGiftLimitReachedMessage(), GiftRequestForm::$giftLimitMessage). Submissions are accepted even if they go over the limit, as long as it was not already reached.
- SlotAssignmentService: lazy, capacity-aware assignment (families in random order) and recalculation of pickup slot windows.
- AddressValidationService: Swiss Post API validation. TLS certificate verified (never withoutVerifying()). No answer (network, certificate, credentials): the address is accepted unchecked, with a warning in the Laravel log, nothing shown to the family, and AddressCheckUnavailableAlertMail queued to the admins at most once per ALERT_INTERVAL_HOURS (24; cause only, never the address nor the exception message, which contains it). Without credentials in .env the check is skipped, no alert. The towns of the settings (validateTown) are accepted the same way, with a warning in the saved message.
- App\Support\LocalTime::format(): date in the local timezone (config app.local_timezone; the app runs in UTC), for emails and texts. A formatted value passed to a mail view with `with` must not have the name of a public property of the mailable (the property wins).
- AdministratorMailer: queueAlert() queues an automatic alert to every admin and logs it in SentMailLog (view layout x-email.alert-layout).
- PhoneValidationService: CH parsing/validation/formatting.
- FamilyMailer: queueForRequest() / queueForEmail() queue a family email and record it in SentMailLog + AdminActionLog.
- AccessLinkReminderService: emails that requested an access link this season without registering (Reminders page), and their reminder.
- NewSeasonInvitationService: families of the previous season, whether they can receive a gift in the new one, and their invitation (Reminders page).
- AccessLinkRequestGuard: limits public access link requests per email, per IP and globally (config mail.access_link_limits); a flood on many IPs blocks all link requests for a while and queues AccessLinkFloodAlertMail to admins once. Client IP needs TRUSTED_PROXIES behind a reverse proxy.
- RegistrationFunnel: anonymous per season/step counters (RegistrationFunnelCounter, no timestamps, no family data) of the family registration flow, read on the RegistrationFunnelStats page. A step is counted once per registration thanks to email_tokens.funnel_steps, which is carried to a new link and deleted with the expired token (a family returning after expiry counts as a new registration). Families that already have a request this season are not counted. A new season invitation counts nothing when sent: opening the link records link_requested (unless already counted) and link_opened. Add a step: constant on the model, RegistrationFunnel::STEPS (flow order), recordFunnelStep() in the form. Recording never throws.
- FamilyDuplicateService: duplicate scoring and merge transaction.
- ProofOfHabitationPurger: command proofs:purge [--dry-run], scheduled daily at 03:30 (also while the site is locked). Deletes the proofs of habitation from the 7th day after the season end_date (RETENTION_DAYS; the request stays, its path becomes null, updated_at unchanged), the stored proofs no longer linked to a request and the abandoned Livewire uploads (both older than 24 hours). A file that cannot be deleted stays linked for the next run. Logged once per run as AdminActionLog::ACTION_PROOFS_PURGED. Refused while a system test snapshot exists (real seasons are moved to the past). Generated PDFs are kept.
- CodeGeneratorService: legacy 4-letter code generator (current production flow uses numeric family/child pattern in Child model).

## Database And Migration Notes

Schema principles:

- UUID PK everywhere for domain tables.
- Cascade deletes on most foreign keys.
- No soft deletes.

Important evolution points:

- children.code moved from unique 4-char to nullable indexed varchar for family/child format.
- seasons.next_family_number counter dropped: family numbers are computed at print time (smallest free number).
- pickup scheduling added with pickup_slots and slot_start/end on gift_requests.
- families.address split into street_name + house_no.
- gift_requests gained proof_of_habitation_path.
- generated_pdfs table tracks exports.
- users gained Fortify two-factor columns.

## Livewire Component Inventory

Family components:

- Home: email link request, season status messaging, throttling.
- GiftRequestForm: token gating, eligibility, family/children CRUD, proof upload, realtime validation. Rules coming from the settings are #[Locked] and read again by submit() (loadEligibilityRules()): add any new rule there.

Admin components:

- Dashboard: season-scoped KPI counters.
- FamilyValidation: household-level queue validation.
- Validation: child (gift) queue validation of validated families, with lock and transaction semantics.
- Reminders ("Relances", admin only): five tabs (?tab=, Reminders::TABS) with their counts. Tabs "Familles refusées" / "Enfants refusés" (correction reminders): lists families (requests) and children of the active season in status rejected ("Refusé", correction expected), with their comment, refusal date and last family edit (FamilySubmissionLog); the checked lines receive their correction request again (CorrectionRequestMail, same comment, access link valid 4 days from now), one email per family, logged as SentMailLog::PURPOSE_CORRECTION_REMINDER. Each family is sent under a row lock of its request (lines corrected in the meantime are skipped); lines without comment cannot be selected. Disabled whenever families cannot modify their request (SeasonService::getRegistrationClosedMessage: admin block or modification deadline passed, season read again on every request); the selection is shared by both tabs. Tab "Liens demandés non utilisés" (App\Services\AccessLinkReminderService, lines UnusedAccessLink): emails with a SentMailLog::PURPOSE_ACCESS_LINK since the season start and no request this season (case-insensitive email), excluded families and families at the consecutive years limit left out. Clicks are not stored: "Lien ouvert" (link_opened in email_tokens.funnel_steps) is only known while the token exists, otherwise "Inconnu"; only unexpired tokens count (the latest one per email); an opened link cannot be reminded (the family is filling the form), nor an email reminded less than UnusedAccessLink::RECENT_REMINDER_MINUTES ago. A known family is reminded at its stored email. Sends of a season run one at a time (Cache lock); the reminder records the link_requested funnel step (counted once per registration). The checked emails (list recomputed server side) receive AccessLinkReminderMail (access link valid 4 days from now, own CustomText texts), logged as SentMailLog::PURPOSE_ACCESS_LINK_REMINDER (last reminder date shown). Disabled when new families cannot register (getRegistrationClosedMessage without request: admin block, deadline passed or gift limit reached). Tab "Nouvelle saison" (Concerns\InvitesFamiliesToNewSeason, App\Services\NewSeasonInvitationService, lines NewSeasonInvitation): every family with a request (any status) in the last season having requests (Season::previousWithRequests()), with its children of that season; not selectable, with the reason, when already registered this season, excluded, at the consecutive years limit or without a child still of the right age (Child::isWithinMaxAge(), same rule as the form). The checked families receive NewSeasonInvitationMail (access link valid 4 days from now, own CustomText texts), logged as SentMailLog::PURPOSE_NEW_SEASON_INVITATION; same block as the access link reminders, one send at a time (Cache lock), list recomputed server side, not again within 10 minutes; "Tout cocher" leaves out the families already invited this season. Active season only (the form is closed otherwise). Tab "Familles par saison" (cross-season, shown even without active season): list of every family on a single page (no pagination) (last name, first name, email); checked seasons are combined with AND (Family::withRequestInEverySeason: a request of any status in each checked season), none checked lists every family.
- LabelGeneration: status transition to printed + PDF generation/history.
- GiftReception: printed -> received transitions.
- GiftDelivery: received -> given transitions.
- ChildrenMonitoring: searchable/paginated child list + monitoring PDF export. Admin only, active season only: gift edit pen, refused child reset to pending, and counter-clockwise arrow to step back a distribution status (received -> printed, given -> received, Child::REVERTIBLE_DISTRIBUTION_STATUSES), logged as AdminActionLog::ACTION_CHILD_STATUS_REVERTED. Blade components x-admin.child-status-actions (badge + action) and x-admin.icon-button (shared icon-only button, icon: pen, refresh, undo).
- SendConfirmations (page "Convocations", /admin/convocations): slot computation + confirmation email queue (families with printed or received children). Compact header, collapsed by default (Alpine, not remembered; browser tests expand it with StaffActor::openConfirmationActions()); the list (used on reception day to follow pickups and call late families) shows every family with a printed card (GiftRequest::withPrintedCards: also those whose gifts were all given), with the family number, pickup status (x-admin.pickup-status: Retiré / Partiel n/m / À retirer) and is sorted by slot, families without slot last, then family number. Auto-refresh (wire:poll every SendConfirmations::REFRESH_SECONDS, refreshList reloads counters + list); "Envoyer les e-mails" asks a confirmation (wire:confirm with the family count, warns of a re-send once emails were sent). Family name opens the family dialog (ShowsFamilyModal, x-admin.family-name-button, shared with ChildrenMonitoring). Families that picked up everything can be hidden: Alpine $persist in localStorage, key per user. Table on desktop, cards on mobile.
- SeasonManagement: season CRUD + pickup window CRUD + overlap prevention.
- SettingsManagement: application settings + city validation + code regeneration on prefix/padding changes.
- TextsManagement: one tab per CustomText group (?tab=, short 'tab' label of the group), all tabs saved together (on a validation error the first tab in error is opened); customizable texts (home intro, registration block reason, season messages, form messages, email subjects/paragraphs, single footer shared by all emails) backed by CustomText.
- UserManagement: invitations (nested UserInvitations component) + role editing + page access matrix per role (App\Services\RoleAccessMap, read from the routes' role / any.role middleware; add new admin pages to RoleAccessMap::PAGES).
- FamilyManagement: searchable and sortable household view; permanent deletion of a family (FamilyDeletionService, every season) for admins only (the page is also open to organizers, checked in the action), logged as AdminActionLog::ACTION_FAMILY_DELETED.
- RegistrationFunnelStats: anonymous statistics of the step where families stop registering, per season.
- Statistics (page "Statistiques", admin only, "Administration" group of the sidebar): evolution of the requests by season (App\Services\Statistics\SeasonStatistics, computed on each load): summary table, registrations by date of a chosen season (registrationsByDay: created_at of the requests, local day), new / returning families, refused / given gifts, ages, towns, gifts. Only seasons starting from SeasonStatistics::FIRST_YEAR (2026, older ones were imported and are incomplete, never use them, even to recognize returning families) that have requests, the latest MAX_SEASONS. Every request counts whatever its status. GiftGrouper groups the free gift texts by similarity (first meaningful word without accent / plural / size; GENERAL_WORDS such as kit, jeu, carte are completed with the next word; typing errors merged); TownNames gives one name per town (towns of the settings).
- FamilyDuplicates: duplicate scan + merge UI + persistent "Ignorer" (FamilyDuplicateDismissal).
- ValidationMessageTemplates: reusable rejection/correction templates.
- DevTools: non-production helper operations (seed, batch transitions, cleanup, access links). Like CssShowcase, blocked in production (route middleware not.production) and hidden from the sidebar and the role access matrix.
- CssShowcase: style preview for shared CSS classes.

## Mail And Queue Behavior

Mails are queued, not sent synchronously:

- AccessLinkMail
- AccessLinkReminderMail (extends AccessLinkMail, only its CustomText keys change)
- NewSeasonInvitationMail (extends AccessLinkMail, own CustomText keys with {famille} / {saison})
- CorrectionRequestMail
- FinalRejectionMail
- GiftReceivedMail
- AccessLinkFloodAlertMail (admins)
- AddressCheckUnavailableAlertMail (admins)
- UserInvitationMail (staff, encrypted in the queue)
- EmailCodeMail (staff 2FA code, encrypted in the queue)

Queue worker is required in dev/prod for expected behavior.

Optional IMAP copy (MAIL_IMAP_COPY_ENABLED in .env, config mail.imap_copy): listener App\Listeners\StoreSentMailCopy on MessageSent appends every sent email to a subfolder of the IMAP Sent folder (MAIL_IMAP_SENT_FOLDER + MAIL_IMAP_SUBFOLDER, created if missing) via SentMailArchiver and the socket-based App\Services\Imap\ImapClient. IMAP failures are logged, never thrown (avoids queue retries re-sending the email). A mailable implementing App\Mail\Contracts\NotArchived (secret link, e.g. UserInvitationMail) is never copied.

## Test Coverage Snapshot

Tests are Pest feature-heavy and cover:

- Auth/registration/password/verification/two-factor pages and guards.
- Family form behavior including proof-of-habitation toggles.
- Settings behavior for city lists, proof flag, code prefix/padding.
- Model behavior for child code generation and gap-free family/child numbering at print time.
- Validation component behavior around code/number assignment.

When changing workflow logic, extend the corresponding Feature tests first.

## System Tests (browser, local database)

End-to-end tests in tests/Browser/System (Pest 5 browser plugin, Playwright Chromium) run the whole season workflow against the local development database. Requirements they verify: _doc/exigences.md (French, ids EXI-<DOMAIN>-<NN>, one table row per requirement: the report parses them).

- Run: composer test:system (= php artisan system-test:run [--filter=] [--headed] [--keep] [--no-build]). Refused unless APP_ENV=local. Needs npm packages installed and npx playwright install chromium once.
- The run: system-test:prepare (snapshot of settings + seasons in storage/app/system-tests/snapshot.json, every real season moved 100 years back, test admin admin@systemtest.invalid with every role), Pest with phpunit.system.xml (MAIL_MAILER=file, IMAP copy off, queue "system-tests"), system-test:cleanup (App\SystemTests\SystemTestCleaner: families / users of the systemtest.invalid domain, seasons named "[Test système] ...", their logs, files and jobs; settings and seasons restored), then the French HTML report storage/app/system-tests/rapport.html (App\SystemTests\Report\SystemTestReport, view system-tests.report; system-test:report regenerates it). The report (with its screenshots and mails) is also copied to public/rapport-tests (config system_tests.public_path, git-ignored, APP_URL/rapport-tests) to be shared.
- The Pest process must not inherit the .env variables loaded by artisan (Laravel reads $_SERVER first, they would override phpunit.system.xml and send real emails): SystemTestRun removes them. SystemTestGuard::ensureSafeMailing() stops every test if the mailer is not "file", the IMAP copy is on or the queue is not the test queue.
- "file" mailer (App\Mail\Transport\FileTransport, not registered in production): each email written to storage/app/system-tests/mails as .eml + .json (recipients, subject, bodies, links), emptied at each run.
- Test helpers (tests/Browser/System/Support): Scenario (journal of steps with requirement ids, notes, screenshots), BrowserSession (waits run in the browser: the app is served by the test process itself, never sleep in PHP), FamilyActor / StaffActor (UI flows), Mailbox (runs the test queue, reads the mail folder), TestSettings (baseline settings), TestSeason, TestFamily (createInDatabase to arrange data), TimeMachine (moves season dates, expires tokens). Time passing is simulated by moving dates in the database.
- Pest's in-process server reuses the application between requests: IsolateSessionPerRequest (test-only global middleware) rebuilds the session store and auth guards at each request, otherwise one tab's login leaks into every other tab.
- Playwright stays at ~1.65: from 1.66 its server quits when its standard input is closed, as the Pest browser plugin does. Do not run update.sh during a run (it deletes the sessions).
- KeepSlowResponseConnection (test-only global middleware) keeps the answer of requests longer than 15 seconds (duplicate scan), otherwise cut by Pest's in-process server.
- Uploads: Pest's in-process server drops multipart files; BrowserSession::attach stores the file through a test-only route (SystemTestCase) and calls Livewire _finishUpload, as after a real upload.
- Illustrated guide (composer guide = php artisan system-test:guide [--headed] [--no-build]): tests/Browser/Guide/GuideTest.php (suite "Guide" of phpunit.system.xml) plays one season with the same actors, and Tests\Browser\Guide\Support\Guide records chapters and steps (step(): team page on a computer, phone(): family page on a phone, mail(), pdf()), each with a French explanation and a screenshot of the current page; $marks (selector or "text=..." => explanation) draws numbered frames (annotate.js), and a mark not found fails the run. App\SystemTests\Report\IllustratedGuide writes public/guide/index.html (git-ignored, APP_URL/guide/index.html, config system_tests.guide_public_path), only when the run passed. Its run files are in storage/app/system-tests/guide (config system_tests.run_folder), so the last test report is kept. Never at the same time as system-test:run (same database). Real people of the local database must not be shown: use $only / $hide. When a page or the workflow changes, update the steps and texts of GuideTest.
- Add a scenario: Scenario::start(id, title, description, group), then $scenario->step(title, [requirement ids], fn) for each step (screenshot: false when the page shows real people of the local database, e.g. the users page: the report is shared), $scenario->finish(). Tests must be files under tests/Browser (the plugin only starts Playwright there).

## Non-Negotiable Conventions For Agents

1. Always use role constants from Role model.
2. Keep queries season-scoped unless intentionally cross-season.
3. Use model status constants, never raw status strings in new code.
4. Preserve transactional + lock behavior in validation and numbering paths.
5. Keep Livewire components lean; extract reusable logic into services/concerns.
6. Respect UUID assumptions in migrations, routing, and tests.
7. Use named routes.
8. Keep user-facing text translatable; French is the primary language.
9. Use shared CSS component classes in Blade (avoid inline utility drift).
10. When comparing lingualized strings, accents should not be taken in account (vélo = velo)

## Risky Areas To Modify Carefully

- Validation queue locking (Cache keys and TTLs).
- Family number and child code assignment concurrency.
- Status transitions that trigger downstream UI/queries.
- Slot assignment math and capacity assumptions.
- Proof file storage paths and download routes.
- Duplicate merge behavior across same-season requests.

## CSS Styling Rules (Mandatory)

Never write raw Tailwind color/spacing/size utilities directly inside app Blade views.
Use shared component classes from resources/css/app.css.
If a class is missing:

1. Add it under @layer components.
2. Include dark variants if color is involved.
3. Document it in this guide.

Disabled confirm buttons: btn-confirm is greyed out automatically with the disabled attribute (use @disabled()). Disabled fields: field-input / field-input-error are greyed out automatically with the disabled attribute.

Notice banners: notice-info / notice-warning / notice-success / notice-error, with notice-title, notice-list and notice-text (free text keeping line breaks) for structured content inside them. Add notice-spaced for bottom spacing above following content.

Layout helpers: section-header (section title row with an action button on the right), mobile-detail-grid + mobile-detail-full (two-column details of a mobile card, full-width item), badge-row (wrapping badges), family-actions (stacked per-row action controls), contact-list (stacked contact lines), inline-form + inline-form-field (single-line field + submit button), button-row (wrapping row of buttons under content), page-stack (vertical spacing between page sections), page-header (compact card: title row with buttons + short summary line), action-bar (inline row of buttons, no top margin), collapsible-toggle + collapsible-chevron (+ collapsible-chevron--open) + collapsible-body (Alpine collapsible section: title button with chevron, body with x-show + x-cloak; [x-cloak] is hidden globally in app.css), card-list + card-compact (stacked compact mobile cards). Button size modifier: btn-sm (combine with any btn-* class). Icon button: btn-icon + btn-icon-svg (small icon-only button, e.g. pen to edit a value), inline-edit (value followed by its inline edit button), gift-sizes (muted height / shoe size next to a gift, from Child::sizes_summary). contact-link + contact-icon (family contact link with icon, combine with link; contact-email lets a long email wrap), contact-list--card (smaller muted contact lines of a mobile card), detail-inline (value after its label on the same line): use the Blade components x-admin.contact.email / phone / address, or x-admin.family-contact for the stacked email / phone / address of a family.

Modal helpers: modal-backdrop, modal-panel (modal-panel--small for a simple dialog box), modal-header, modal-body, modal-footer (+ modal-actions for right-aligned OK / Annuler buttons).

Table helpers: table-full (full width table with row dividers), table-head (thead background), table-divider (tbody row dividers), table-compact (on the table: smaller cell padding, more rows on screen), row-done (dimmed row / card of a finished item), table-header-center + table-cell-center (centered matrix columns), access-granted / access-denied (✓ / — marks of the role access matrix).

Statistic helpers: stat-bar (horizontal bar on a progress element, no inline width needed), stat-grid (responsive three-column grid, stat-grid--spaced adds top spacing), stat-item (centered statistic inside a stat-grid), stat-pair (two statistics side by side inside one stat-card, e.g. families / children).

Chart helpers (no JavaScript library, no inline style): use the Blade components x-admin.chart.columns (grouped SVG columns, geometry in App\Support\ColumnChart; dense for many categories such as days), x-admin.chart.histogram (horizontal bars, one per season, on progress elements) and x-admin.chart.legend. Classes: chart-series-1 to chart-series-8 (color of a series for the mark or swatch, light + dark, order validated for color blindness: do not reorder, never on text), chart-grid-layout (cards of charts, two columns on wide screens), chart-card (combine with stat-card: never split between two printed pages), chart-legend + chart-legend-item + chart-swatch, chart-svg (+ chart-svg--dense, inside chart-scroll), chart-filter (field above a chart, slot filter) + chart-grid / chart-axis / chart-text / chart-value / chart-column / chart-mark, chart-rows + chart-row + chart-row-label / chart-row-summary / chart-row-bars, chart-bar-line + chart-bar + chart-bar-value.

Text helpers: text-multiline (free text keeping line breaks, e.g. custom texts outside notices), intro-text (introduction paragraph on public pages, combine with text-multiline for custom texts), pickup-address (pickup address on its own line under the family pickup commitment sentence).

Passkey helpers: passkey-block (passkey button, separator and error under the login form), passkey-list + passkey-item (bordered list of the passkeys of an account).

Tab helpers: tab-bar (row of tabs above the content), tab-item (tab button) + tab-item--active (current tab) + tab-item--error (tab holding a field in error).

Selectable list helpers: checkbox-input (row / select-all checkbox), checkbox-group + checkbox-option (wrapping group of labelled checkboxes, e.g. season filters), table-header-checkbox + table-cell-checkbox (narrow checkbox column), selection-bar (selection count + action button), table-cell-comment (free text comment cell keeping line breaks), cell-subtext (small muted second line in a table cell).

Form helpers: field-help (help text under a field), placeholder-tag (inline token such as {site}).

Blade directives (App\Services\TextLinkifier), for every custom text and rejection comment, escaping the text and turning URLs (http(s)://, www.) into links:

- @multiline($text): line breaks as <br> (HTML emails).
- @linkify($text): links with the link class, line breaks kept by CSS (notice-text / text-multiline / whitespace-pre-line) on pages.

Printing: the @media print rules at the end of app.css print every page in light mode (the dark variant is off), without sidebar nor header.

Test website: every layout <body> carries @envBodyClass, which adds env-test (pink page background) when APP_ENV=test. Add it to any new layout.

Live visual reference remains available at /admin/css-showcase (not in production).

## Common Agent Tasks

Add an admin page:

1. php artisan make:livewire Admin/MyPage
2. Register route in routes/web.php under /admin with role middleware
3. Create or update corresponding Blade view in resources/views/livewire/admin
4. Add entry in resources/views/layouts/app/sidebar.blade.php

Add domain model/migration:

1. Use UUID primary key and foreignUuid constraints.
2. Add status constants where relevant.
3. Add relationships and casts explicitly.
4. Add/adjust Pest Feature tests for behavior.

Modify validation or lifecycle logic:

1. Update statuses via model methods.
2. Preserve transaction + lock guarantees.
3. Verify all downstream list filters (dashboard/reception/delivery/confirmations).
4. Run composer test.
