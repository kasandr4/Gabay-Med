# GabayMed workflows for flowcharts and DFDs

## Scope and evidence limits

This document describes the behavior found in the PHP code in this workspace. Each workflow step names its implementing page, action endpoint, or shared helper. Table names and columns below are taken from SQL statements in that code.

**Schema limitation:** `database/migrations/` and migration SQL files are not present in this workspace, and a live database connection was not available during this read-only review. Consequently, the code-referenced table names and columns below have **not** been verified against the current MySQL schema with `SHOW COLUMNS`. Treat this as a code-derived schema map, not a database-schema certification. No database data was changed.

No credentials are included. A few internal/retired code paths and discrepancies that cannot be resolved from the available files are marked **UNCLEAR** at the end.

### Diagram notation

- `[START]`, `[END]`, `[PROCESS]`, `[DECISION]`, `[INPUT/OUTPUT]`, and `[DATA]` are flowchart node types.
- `Swimlane — Actor` identifies who acts or receives the output.
- A table named after `[DATA]` is a code-observed read/write, not a claim that its live schema was checked.
- Patient-facing UI calls the landing page **Home**. A walk-in is **booked**; the appointment’s `checked_in_at` is populated because the person is already at the front desk. **Admitted** at the front desk refers to checking in an existing appointment.
- An appointment consultation outcome can also be stored as `admitted`; that field value and its patient-facing wording are described as implemented, but it does not itself create a confinement.

## 1. Patient sign-up, identity verification, login, password reset, and logout

### A. Purpose

Create an online patient account only after email verification and front-desk review of a valid ID. Authenticate users to their role portal and provide recovery by one-time email code.

### B. Actors

Patient / registering person; Front Desk staff; Admin (account administration); email/SMTP service.

### C. Trigger and preconditions

The public user selects **Create an Account**, **Sign In**, or **Forgot password?**. Sign-up requires an adult patient (18+) and a working email for verification. A child is added under a parent/guardian through **My Family**, not as an independent sign-up.

### D. Step-by-step flow

1. `[START]` **Swimlane — Patient:** open `register.php` from the public landing page.
2. `[INPUT/OUTPUT]` **Patient:** enter personal/contact/address/health fields, username and password; choose an accepted government ID type; enter its ID number; upload the required ID front and optionally the back; accept the ID-review consent.
3. `[PROCESS]` **System — `register.php`, `includes/registration.php`:** validate required fields, adult birthdate, sex, username, Philippine mobile number, email, password, ID type/number, upload content and size. ID files are limited to 5 MB and JPG/PNG/PDF. Existing guest records can be linked later; an existing active account or an in-progress sign-up holding the same username, email, or phone prevents a duplicate.
4. `[DATA]` **System:** save the request, password hash, ID-file metadata and request details to `registration_requests`; save ID files under `uploads/valid_ids`. Do **not** create an online user account yet.
5. `[PROCESS]` **System — `includes/registration.php`:** generate a six-digit email code, store only its password hash and expiration, and send it through `includes/mailer.php` / SMTP. Redirect to `register-verify.php`.
6. `[INPUT/OUTPUT]` **Patient:** enter the emailed code on **Verify your email**. A code expires after 10 minutes; there may be at most five sends per request, at least 60 seconds apart, and five wrong attempts before a new code is needed. The person can request a new code or change the email.
7. `[DECISION]` **System:** is the code valid, unused, unexpired, and below the wrong-attempt limit? **No:** keep the sign-up at email verification and show the relevant error. **Yes:** set the request to `id_pending`, assign a `REG-YYYY-####` number, and notify active Front Desk staff that an ID is waiting.
8. `[PROCESS]` **Front Desk — `staff/id-verification.php`:** review the queue and uploaded ID; open the request and choose approve or reject. A senior/PWD priority lane may be verified when the ID supports it.
9. `[DECISION]` **Front Desk — `staff/id-verification-actions.php`, `includes/registration.php`:** approve? **No:** provide a reason (and optional note); the request becomes `rejected` and the person is emailed the reason. **Yes:** create the patient account or link the matching `account_status='guest'` walk-in record; approve may also persist eligible priority verification. Email the person that sign-in is ready.
10. `[PROCESS]` **System — `includes/registration.php`:** remove ID files after the retention interval. Unverified email requests older than 24 hours are removed; approved/rejected ID files are deleted after 30 days, while the decision record remains.
11. `[INPUT/OUTPUT]` **Patient:** sign in at `login.php` with username or email and password. A successful sign-in resets applicable counters, regenerates the session ID, records a login audit entry, then redirects by role: patient Home, doctor Home, Admin Home, pharmacist Home, Laboratory queue, or the staff-type-specific Home.
12. `[DECISION]` **System — `login.php`, `includes/login_throttle.php`:** does the account or device exceed the configured failed-attempt threshold? **No:** a wrong password increments counters; an unknown username/email increments the device counter and returns a generic account-not-found message. **Yes:** refuse login for the configured lockout period. Defaults in the code are three attempts and 30 seconds; Admin can configure these values. The device counter is keyed by the server-observed remote address and resets after success, lockout expiry, or 15 quiet minutes.
13. `[INPUT/OUTPUT]` **Patient or staff user:** choose **Forgot password?**, enter the account identifier, then enter the emailed code and a new password on `forgot-password.php` and `reset-password.php`.
14. `[PROCESS]` **System — `includes/password_reset.php`:** issue a six-digit, one-use code valid for 10 minutes; store its hash in `password_resets`; void older unused codes. The code permits up to five wrong guesses. The browser is limited to three requests in ten minutes, and an account to five requests per hour.
15. `[DECISION]` **System — `reset-password.php`:** valid code and password? **No:** show an error and count wrong guesses; the code is voided at the limit. **Yes:** update the password, consume all unused reset codes, clear the account login lockout, audit the reset, email a notice, and redirect to Sign In. Reset does not automatically sign in.
16. `[PROCESS]` **User — `logout.php`:** end the session and write a logout audit entry when a user was signed in; redirect to the public landing page.
17. `[END]` **System:** user reaches the role portal or returns to public Sign In.

### E. Status changes

- `registration_requests.status`: `email_pending` → `id_pending` after a correct email code → `approved` or `rejected` after Front Desk review.
- A person with an existing walk-in `users.account_status='guest'` is linked and changed to `active` on approval; otherwise a patient `users` row is created.
- Login state is session-based; failed attempts update `users.failed_attempts` / `users.lockout_until` and `login_device_attempts`.
- Password reset marks `password_resets.used_at`; it clears `users.failed_attempts` and `users.lockout_until`.

### F. Business rules and validations

- Independent accounts require age 18–120, valid sex, required address/contact/health fields, unique username/email/mobile, and an accepted password. Password rule: 8–72 characters, uppercase, number, and special character.
- Phone is normalized to `+639XXXXXXXXX`; ID numbers use the permitted character/length rule in `register.php`.
- The front desk may link a guest record with the same phone rather than creating a duplicate.
- The app does not disclose whether a password-reset account exists in normal mode; users without a valid account email need administrator assistance.
- **UNCLEAR:** the Forgot Password page describes username/email, but `find_resettable_user()` treats a non-email identifier as a phone number. See the UNCLEAR list.

### G. Notifications sent

- Sign-up code and reset code/password-change confirmation: external email/SMTP.
- Correct email verification: in-app notification to active Front Desk staff.
- Front Desk approval/rejection: email to the registering person.
- Login/logout and password reset: `audit_log`; these are not bell notifications.

### H. Tables touched

`registration_requests` (insert/update/read); `users` (lookup, create/link/update); `password_resets` (insert/update/read); `login_device_attempts` (read/insert/update/delete); `notifications` (insert/read); `audit_log` (insert).

## 2. My Family: add a child, book for a child, and age 18

### A. Purpose

Let an adult patient maintain child records and act for those children in appointments and patient-record views.

### B. Actors

Patient parent/guardian; child as the patient whose record is created; Front Desk staff for a walk-in child.

### C. Trigger and preconditions

An authenticated, active patient opens **My Family**. A child must be under 18 when added/edited; a guardian must be an adult.

### D. Step-by-step flow

1. `[START]` **Patient:** open `patient/family.php` (**My Family**) and choose to add a child.
2. `[INPUT/OUTPUT]` **Patient:** provide child's name, sex, birthdate, and relationship.
3. `[PROCESS]` **System — `patient/family.php`, `includes/family.php`:** validate names, sex, date, age, and relationship. Create a patient row with `guardian_id`, `guardian_relationship`, no phone/email/password, `account_status='guest'`, and the parent's address; or update the linked child's details.
4. `[DATA]` **System:** store child as a row in `users`; there is no separate family-members table in the code paths reviewed.
5. `[PROCESS]` **Patient:** choose **Book an Appointment** and select the linked child as the person being booked for. `family_can_act_for()` checks the relationship server-side.
6. `[INPUT/OUTPUT]` **Patient:** appointment, prescription, lab, history and confinement pages can show the parent's own record and linked children; filters allow **Everyone**, **Me**, or a child.
7. `[PROCESS]` **System — `includes/notifications.php`:** when a child without a password triggers a notification, redirect it to the guardian and prefix the message with the child's first name.
8. `[DECISION]` **System:** is the child still linked and permitted? **No:** reject an attempt to act for an unrelated patient. **Yes:** proceed using that child's `user_id` and medical record.
9. `[END]` **System:** child actions and results remain attached to the child's patient record, while eligible portal access and notifications remain with the guardian.

### E. Status changes

Child creation writes `users.account_status='guest'`, `users.status='active'`; updates change demographics/relationship only. No age-based status transition was found.

### F. Business rules and validations

- A child must be born before today and be younger than 18; a parent/guardian must be at least 18. Accepted relationships are Son, Daughter, Grandchild, Niece / Nephew, and Ward.
- Walk-in staff can register an under-18 patient only by linking the child to an adult patient already found by the guardian's mobile number.
- `family_children()` selects linked, non-archived patient rows by `guardian_id`; it does not filter by current age.
- **Code-observed age-18 behavior:** a child row is not automatically detached, converted, or given login access at 18. The row remains listed and linked; an adult can still be selected by the guardian in paths that use `family_people()`. Do not diagram an automatic transition that is not implemented.

### G. Notifications sent

Notifications about a linked child are routed to the guardian by the shared notification helper; the exact event-specific messages are listed in workflow 14.

### H. Tables touched

`users` (child insert/update and guardian lookup); event-specific patient tables such as `appointments`, `prescriptions`, `lab_requests`, `lab_orders`, `confinements`; `notifications` (guardian routing).

## 3. Patient appointment booking and cancellation

### A. Purpose

Match a patient's checked symptoms to an active department, assign an available doctor, offer available times, and record a confirmed appointment. Patients can cancel directly with a required reason.

### B. Actors

Patient or parent/guardian booking for a linked child; System; assigned Doctor; email/SMTP for cancellation email.

### C. Trigger and preconditions

An active patient opens **Book an Appointment**. The patient must not be blocked/confined or already hold an active appointment, and must have sex recorded in My Profile.

### D. Step-by-step flow

1. `[START]` **Patient:** open `patient/book-appointment.php`; choose self or linked child.
2. `[INPUT/OUTPUT]` **Patient:** select symptom checkboxes; optionally describe the concern/other symptoms and add notes for the doctor. Choose **Soonest available** or a future date/month search when offered.
3. `[PROCESS]` **System — `patient/book-appointment-actions.php`, `patient/includes/symptom_catalog.php`:** validate the symptom keys and patient sex/age; derive a department from the checked symptoms. Pregnancy/women's-health selections are restricted by sex; an unsure concern routes by age (Pediatrics for a child, Internal Medicine otherwise).
4. `[DECISION]` **System:** is the department active, is there a doctor, and does a doctor have an open slot in the selected search window? **No:** show the relevant unavailable/phone-the-front-desk message. **Yes:** order active doctors by their booked count this week and select the least busy doctor with an available slot grid.
5. `[PROCESS]` **System — `includes/schedule_resolver.php`, `includes/slot_grid.php`:** combine weekly schedules with date overrides; skip Sundays, breaks slots around 11:00–13:00 lunch, respect department consultation duration, doctor's duty hours and per-day patient capacity, and exclude already booked slots.
6. `[INPUT/OUTPUT]` **Patient:** choose a date and time from the returned doctor grid, review the booking details, and confirm.
7. `[PROCESS]` **System — `patient/book-appointment.php`:** revalidate symptoms-to-department, patient relationship/status, doctor and department, schedule, capacity, time validity and slot availability on the final POST; insert `appointments` with status `confirmed`.
8. `[DATA]` **System:** store `patient_id`, `doctor_id`, `department_id`, symptom snapshot/details, notes, selected time, and `status='confirmed'`; `booking_source` is not set to walk-in for an online booking.
9. `[OUTPUT]` **System:** show confirmation and the signed appointment reference number. Patient Home displays the next appointment and QR derived from that reference; appointment detail/history can display the same reference.
10. `[PROCESS]` **System:** notify patient and assigned doctor of the new booking.
11. `[DECISION]` **System:** slot or patient uniqueness conflict on the final insert? **Yes:** show “just taken” or already-has-active-appointment message and require another booking attempt. **No:** booking completes.
12. `[PROCESS]` **Patient — `patient/appointment-detail.php` or `patient/book-appointment.php`:** request cancellation, provide a reason and confirm.
13. `[DECISION]` **System — `includes/cancellation_policy.php`:** reason is non-empty and at most 500 characters, and appointment still belongs to patient and is `pending`/`confirmed`? **No:** refuse. **Yes:** immediately set `cancelled`; do not queue for Admin review.
14. `[DECISION]` **System:** is cancellation within the Admin-configured late-cancellation window, including after slot start? **Yes:** increment `users.late_cancel_count`, tell patient that it was logged as late, and notify Doctor. **No:** cancel without the late flag increment and notify Doctor.
15. `[END]` **System:** patient and doctor are notified; patient may make a new booking subject to the active-appointment rule.

### E. Status changes

- Current online booking writes `appointments.status='confirmed'`; flow guards also recognize `pending`.
- Successful cancellation changes `pending`/`confirmed` → `cancelled` and records `cancellation_reason`.
- No-show status and penalty are covered by workflow 4.
- The booking UI re-derives its result on submission; client-side doctor/slot choices are not trusted as proof of availability.

### F. Business rules and validations

- Only one active appointment (`pending` or `confirmed`) per patient, across departments.
- The normal window is configurable (`booking_window_days`, default 15). The optional future month search accepts a start date today through six months ahead; selected search length is capped in the endpoint.
- Department assignment and doctor are automatic in the normal symptom-checkbox flow; patient does not manually override the matched department/doctor there.
- Slots must be in effective duty hours, not at/over capacity, not already taken, and not past. The shared slot builder excludes Sundays and the lunch break.
- Cancellation is direct; the previous Admin-gated cancellation-request workflow has been removed. The UI displays the live late-cancellation window text from System Settings.

### G. Notifications sent

- Booking: patient and assigned Doctor.
- Cancellation: patient in-app notification and email (if email exists), plus assigned Doctor.

### H. Tables touched

`users` (patient/guardian status and profile); `departments` (match); `appointments` (read/insert/update); `doctor_weekly_schedules`, `doctor_schedule_overrides` (schedule); `system_settings` (booking/cancellation policy); `notifications` (insert).

## 4. Missed appointments, no-shows, blocked accounts, and front-desk arrival

### A. Purpose

Check in patients who arrive for an existing appointment, book walk-ins as walk-ins, enforce missed-visit penalties, and maintain the Front Desk queue.

### B. Actors

Front Desk staff; Patient; Doctor; System.

### C. Trigger and preconditions

Front Desk opens **Patient Admission** / **Check In** or **Walk-in Booking**. The no-show sweep runs when `staff/check-in.php` loads.

### D. Step-by-step flow

1. `[START]` **Front Desk:** open `staff/check-in.php`; look up an appointment by reference, name, or mobile, or scan a QR.
2. `[PROCESS]` **System — `includes/no_show_policy.php`:** sweep appointments still `pending`/`confirmed`, unchecked, and at least the configured grace period past slot start (default 30 minutes). Mark eligible ones `no_show`.
3. `[DATA]` **System:** for each newly marked appointment, increment `users.no_show_count`. At the configured strike limit (default three), set patient `users.status='blocked'`.
4. `[OUTPUT]` **System:** notify patient about the no-show or, at the strike limit, that the account is blocked and they should visit Front Desk to reactivate it.
5. `[DECISION]` **Front Desk / System — `staff/check-in-process.php`:** is the searched reference valid and tied to the appointment? Is the appointment today, still `pending`/`confirmed`, not checked in, and within the window from 30 minutes before slot through the configured late grace? **No:** refuse and explain why. **Yes:** continue.
6. `[INPUT/OUTPUT]` **Front Desk:** verify identity. If the patient has an unverified Senior/PWD priority, confirm the ID and enter its number.
7. `[PROCESS]` **System:** atomically set `appointments.checked_in_at=NOW()`; if required, persist priority verification fields on `users`. A duplicate verified ID under another patient produces a warning but does not block check-in.
8. `[DATA]` **System:** update appointment check-in and priority-verification fields; create notifications for patient and Doctor.
9. `[OUTPUT]` **System:** UI says the existing appointment is **Admitted**; the Doctor sees the patient in **Today's Patients** / queue.
10. `[PROCESS]` **Front Desk — `staff/walk-in.php`:** for a person without a suitable active appointment, find an existing patient or register a new adult; a minor is recorded against an adult guardian. Staff verify priority ID face-to-face.
11. `[INPUT/OUTPUT]` **Front Desk:** record symptoms/notes, choose an available department/doctor/slot for that day, read the details back to the patient, confirm the required acknowledgement, and verify priority ID if applicable.
12. `[DECISION]` **System:** is there an active appointment already, an unavailable doctor/slot, invalid patient/priority data, or slot conflict? **Yes:** refuse or return to selection with an error. **No:** insert a walk-in appointment.
13. `[DATA]` **System — `staff/walk-in.php`:** set appointment `status='confirmed'`, `booking_source='walk_in'`, and `checked_in_at=NOW()` so the patient is immediately in the queue. The patient is **booked**; this is not the existing-appointment admission flow.
14. `[OUTPUT]` **System:** notify patient and Doctor about the booked walk-in; Doctor's queue can show the patient immediately.
15. `[END]` **Front Desk / Doctor:** continue the patient's visit from the appropriate queue.

### E. Status changes

- Existing appointment check-in does not change `appointments.status`; it sets `checked_in_at`.
- Walk-in insert uses `status='confirmed'`, `booking_source='walk_in'`, and a non-null check-in time.
- Missed visit: `pending`/`confirmed` → `no_show`; patient strike count increments; third (configurable) strike sets `users.status='blocked'`.
- Admin/authorized staff can reactivate a blocked patient's status through user-management workflows; this review did not trace every recovery variant.

### F. Business rules and validations

- No-show sweep is triggered by Front Desk check-in page loads rather than a cron job.
- No-show requires no check-in and sufficient time past slot start; recording is guarded to prevent repeat increments.
- Existing appointment check-in accepts only today's appointment, not already checked in, and not more than 30 minutes early; late grace is configurable.
- Priority ID number is required with confirmation when an unverified non-regular priority is presented.
- A patient can hold only one active appointment; walk-in action refuses a second active visit.
- Walk-in priority options in `staff/walk-in.php` are Regular, Senior Citizen, PWD, and Indigenous Peoples (IP). No pregnant priority-lane value was found in this walk-in form.
- The check-in labels shown in the queue distinguish future, open-now, late, and checked-in appointments.

### G. Notifications sent

- No-show: patient; blocked at threshold: patient with Front Desk instruction.
- Existing check-in: patient and Doctor.
- Walk-in booking: patient and Doctor.

### H. Tables touched

`appointments` (read/update/insert); `users` (patient, guardian, priority, no-show, status); `departments`; `doctor_weekly_schedules`; `doctor_schedule_overrides`; `system_settings`; `notifications`; `audit_log` where an audited action is performed.

## 5. Doctor: queue, consultation, diagnosis, prescription, lab request, follow-up, confinement, surgery

### A. Purpose

Complete a checked-in visit, document clinical findings and outcome, issue prescriptions/lab requests, plan follow-up or confinement, and manage surgery schedule and lab-result review.

### B. Actors

Doctor; Patient (or guardian for child); Laboratory; Pharmacist / dispensing staff.

### C. Trigger and preconditions

Doctor opens **Today's Patients**. Consultation processing verifies that the appointment belongs to that Doctor and has a front-desk check-in timestamp.

### D. Step-by-step flow

1. `[START]` **Doctor:** sign in and open Doctor Home or **Today's Patients** (`doctor/dashboard.php`, `doctor/todays-queue.php`).
2. `[OUTPUT]` **System:** list patients who have been checked in for the doctor's queue.
3. `[PROCESS]` **Doctor — `doctor/consultation.php`:** open a patient's consultation; review appointment symptoms, notes, and available history.
4. `[INPUT/OUTPUT]` **Doctor:** enter findings and clinical notes; choose the consultation outcome; select diagnoses from active diagnosis suggestions; optionally select medicine suggestions/dosing, prescriptions, laboratory tests, follow-up, or an admitted outcome.
5. `[DECISION]` **System — `doctor/consultation-process.php`:** is appointment still assigned to this doctor/patient and checked in, and is it unresolved? **No:** refuse. **Yes:** process the consultation.
6. `[PROCESS]` **System:** transactionally set appointment status to `completed`, insert `consultations`, snapshot selected diagnoses in `consultation_diagnoses`, insert prescription rows, and create lab request/orders where selected. Prescription lines use the catalog medicine when selected and preserve medicine/instruction text.
7. `[DATA]` **System:** update `appointments`; insert to `consultations`, `consultation_diagnoses`, `prescriptions`, `lab_requests`, and `lab_orders` as applicable. The lab request is one numbered `LR-####` request with one order row per chosen test.
8. `[PROCESS]` **System:** notify the patient of the consultation outcome; notify patient and relevant laboratory accounts when a lab order is created.
9. `[OUTPUT]` **Patient / Doctor:** prescription and lab-order details are visible in their respective pages. Doctor can print the prescription slip (`doctor/print-pharmacy-slip.php`) with doctor details including PRC/PTR where available; patient may reprint a personal copy. The patient slip is not required for current dispensing.
10. `[PROCESS]` **Doctor — Diagnosis Suggestions (`doctor/diagnosis-suggestions.php`, `includes/diagnosis_editor.php`):** edit suggested diagnosis text/ICD-10, search terms, notes, linked medicine/lab suggestions; choose **Save**, **Save & mark reviewed**, or switch a diagnosis off/on.
11. `[DECISION]` **System:** is diagnosis active? **No:** omit it from consultation search/suggestions. **Yes:** make it selectable. The consultation save snapshots the diagnosis label and code for the record.
12. `[PROCESS]` **Doctor — `doctor/follow-up-process.php`:** schedule a follow-up with a date/time and reason. The helper validates the Doctor's schedule/capacity and appointment conflicts; it creates a real appointment (`is_follow_up=1`) and links it from `follow_ups`.
13. `[OUTPUT]` **System:** notify patient/guardian of the scheduled follow-up; it appears on patient Home as an appointment, and only unbooked follow-ups appear in the separate reminder list.
14. `[PROCESS]` **Doctor — `doctor/confine-patient-process.php`:** separately place a patient into confinement when appropriate. The process checks patient status, emergency contact, and absence of another active confinement; creates a confinement and optionally an initial note.
15. `[DATA]` **System:** insert `confinements` and optional `confinement_notes`; set patient `users.status='confined'`; cancel future unchecked pending/confirmed appointments.
16. `[PROCESS]` **Doctor — confinement pages:** add progress notes, inpatient lab requests, and discharge information. `doctor/confinement-discharge-process.php` closes the confinement, records discharge medications/outcome, and restores patient status except deceased.
17. `[PROCESS]` **Doctor — surgery schedule pages/actions:** create/update/cancel the doctor's surgery schedule; the action validates status and notifies the relevant doctor(s) according to the operation.
18. `[PROCESS]` **Doctor — `doctor/lab-review-actions.php`, `includes/lab_review.php`:** review a lab request once its tests are released; write the doctor's interpretation/confirmation. The patient view shows interpretation only after review is recorded.
19. `[END]` **System:** consultation, pharmacy, laboratory, follow-up or inpatient work continues in the corresponding portal.

### E. Status changes

- Consultation completes appointment: `pending`/`confirmed` → `completed`. Check-in is a prerequisite and is stored separately in `checked_in_at`.
- Prescription line: normally `pending` → `dispensed`, `void`, or `out_of_stock` through dispensing. Discharge medication lines have their own similar statuses.
- Follow-up: `follow_ups.status='scheduled'`; a booked follow-up links to an appointment row with `is_follow_up=1`.
- Confinement: patient `users.status` becomes `confined`; discharge outcomes recovered/transferred/DAMA restore `active`; deceased sets `deceased`. Confinement has a null `discharge_status` while active and a populated discharge outcome when closed.
- Diagnosis suggestions carry `diagnoses.is_active`; inactive suggestions are excluded from search.
- Lab request/release statuses are detailed in workflow 8.

### F. Business rules and validations

- A doctor cannot complete another doctor's appointment or one that has not been checked in.
- A consultation outcome of `admitted` is not itself the confinement action; a separate confinement workflow writes the inpatient record and patient status.
- Confinement requires active patient, emergency contact and no current confinement. It cancels future unchecked appointments; no automatic link from confinement to an originating appointment is stored in the reviewed code.
- Follow-up booking obeys schedule, available slot, capacity, patient active-appointment and duplicate-slot guards.
- Lab tests must be in the active `lab_tests` catalog; section overrides must be active.
- Prescription slip contains the prescription and clinician identity/license fields; actual pharmacy dispensing is handled by staff.
- **UNCLEAR:** the surgery feature's full data/status lifecycle and all surgery table columns were not independently verified against migrations.

### G. Notifications sent

- Consultation outcome: patient (guardian receives child notification).
- Follow-up: patient; doctor schedule conflict can separately notify patient and Front Desk.
- Lab request: patient and section-relevant Laboratory users.
- Confinement/discharge: patient/guardian and assigned staff according to process-specific notification calls.
- Surgery schedule actions notify the designated doctor(s); the precise recipient depends on action.

### H. Tables touched

`appointments`; `consultations`; `diagnoses`; `consultation_diagnoses`; `diagnosis_medicines`; `diagnosis_lab_tests`; `inventory_medicines`; `prescriptions`; `follow_ups`; `doctor_weekly_schedules`; `doctor_schedule_overrides`; `confinements`; `confinement_notes`; `confinement_discharge_medications`; `lab_requests`; `lab_orders`; `lab_tests`; `lab_sections`; `notifications`; `audit_log`. Surgery data-store name is code-referenced as `surgery_schedules`.

## 6. Doctor schedules, unavailability, conflicts, and rescheduling

### A. Purpose

Define recurring weekly doctor hours and date-specific exceptions, expose effective availability to booking, and resolve existing appointments affected by schedule changes.

### B. Actors

Admin; Doctor; Front Desk staff; Patient; System.

### C. Trigger and preconditions

Admin opens **Doctor Schedules** to configure recurring periods. A Doctor opens their schedule to add a date override or resolve affected appointments.

### D. Step-by-step flow

1. `[START]` **Admin:** open `admin/doctor-schedule.php`; choose the Doctor, weekly day, hours, capacity, effective-from/to period; save/publish the recurring schedule.
2. `[PROCESS]` **System — `admin/doctor-schedule-actions.php`:** validate and insert/update/archive/toggle/publish `doctor_weekly_schedules`; prevent overlapping conflicting active periods.
3. `[PROCESS]` **System — `includes/schedule_resolver.php`:** for a date, use a non-`no_change` override in preference to recurring schedule; absent schedule means off duty.
4. `[OUTPUT]` **Admin:** monthly calendar uses the same effective schedule result; booking slot grids use it too.
5. `[PROCESS]` **Doctor — `doctor/my-schedule.php`, `doctor/my-schedule-actions.php`:** mark a date available, half-day, emergency leave, training, meeting, or unavailable; optionally supply hours/reason/notes; inspect **Needs Follow-Up** appointments affected by the change.
6. `[DECISION]` **System:** does the override or recurring-schedule change make an existing active appointment fall outside effective hours or capacity? **No:** save without conflict work. **Yes:** preserve the appointment and notify affected Patient and active Front Desk staff; expose the conflict for resolution.
7. `[PROCESS]` **Doctor:** resolve each affected visit from the Doctor schedule's **Needs Follow-Up** workflow. The Doctor selects a valid replacement slot, cancels, or takes another available resolution; Front Desk receives an informational notice but the reviewed current interface is read-only for Front Desk conflict handling.
8. `[DATA]` **System:** update appointment slot/status as the chosen resolution and append history to `appointment_reschedule_history` where the reschedule action records it.
9. `[DECISION]` **System:** has the recurring schedule's effective period ended? **Yes:** no active recurring row applies after that date, so the doctor resolves off duty unless a date override makes them available. Existing appointments are not automatically deleted by the period ending; conflict detection is responsible for identifying affected active bookings within its configured horizon.
10. `[END]` **System:** the monthly calendar and all booking/reschedule slot grids resolve to the same effective schedule.

### E. Status changes

- `doctor_weekly_schedules.status` supports active/inactive and schedule archival; `effective_from` / `effective_to` bound its period.
- `doctor_schedule_overrides.status`: `no_change`, `available`, `half_day`, `emergency_leave`, `training`, `meeting`, `unavailable`.
- Calendar buckets are available, off_duty, leave, half_day.
- Rescheduling changes appointment slot data and records history; cancellation changes status to `cancelled`.

### F. Business rules and validations

- Override wins when status is not `no_change`. `available` inherits recurring hours if override hours are absent; `half_day` requires its own hours. Off statuses remove duty for the date.
- An override-only on-duty date uses fallback capacity 20 if no recurring capacity exists.
- Weekly schedule conflict search is bounded by `booking_window_days`; slot validity shares resolver/grid logic with booking.
- Front Desk is notified for awareness; conflict resolution is performed through Doctor schedule tools in the reviewed current behavior.

### G. Notifications sent

- Affected patients: their doctor is unavailable and staff/doctor will handle rescheduling; patients may cancel and rebook.
- Active Front Desk staff: schedule unavailable/conflict notice.
- Patient: doctor reschedule/cancellation result.

### H. Tables touched

`doctor_weekly_schedules`; `doctor_schedule_overrides`; `appointments`; `appointment_reschedule_history`; `users`; `departments`; `system_settings`; `notifications`.

## 7. Laboratory: routed queues, specimen, results, verification, referral, release

### A. Purpose

Route doctor-ordered tests to the correct Laboratory section, record specimen and result work, require independent Pathologist verification where configured, then release results to Patient and Doctor.

### B. Actors

Doctor; Medical Technologist; Pathologist; Patient/guardian; outside laboratory where a test is referred.

### C. Trigger and preconditions

A Doctor saves a consultation or inpatient order with selected active tests. A Laboratory user opens the queue for their assignment.

### D. Step-by-step flow

1. `[START]` **Doctor:** add test(s) in consultation or confinement order.
2. `[PROCESS]` **System — `includes/lab_requests.php`:** validate each selected test against active `lab_tests`; assign its active catalog section or a mapped section; accept only an active manually selected section. A test with no match may remain unassigned.
3. `[DATA]` **System:** create one `lab_requests` record (`LR-####`) and one `lab_orders` record per selected test; persist doctor, patient, source consultation/confinement, notes, test and section.
4. `[OUTPUT]` **System:** notify the patient and only Laboratory users whose assigned section can see at least one requested test. Unassigned-section tests are visible to all section assignments under the shared queue rules.
5. `[PROCESS]` **Medical Technologist / Pathologist — `laboratory/queue.php`, `laboratory/queue-actions.php`:** view only permitted orders; accept/collect the specimen using **Sample collected**.
6. `[DATA]` **System:** move order to `accepted`; specimen collection fields are recorded by the queue action.
7. `[PROCESS]` **Medical Technologist — `laboratory/result-entry.php`, `laboratory/result-actions.php`:** enter measured value(s), remarks and, where required, attach a result file. Parameter definitions and reference ranges come from the lab catalog.
8. `[DECISION]` **System — `includes/lab_results.php`:** does the order require Pathologist verification? **Yes:** save result rows and move to `for_verification`. **No:** release through the allowed result path and set completed.
9. `[PROCESS]` **Pathologist — `laboratory/verify-results.php`, `laboratory/result-actions.php`:** review result, then release or return it to the entering user with a correction reason. A user may not verify their own entered result.
10. `[DECISION]` **Pathologist:** release? **Return:** notify result-entering user; preserve the order for correction and resubmission. **Release:** mark order `completed`, set release user/time, and make its result available to the patient and doctor.
11. `[PROCESS]` **Medical Technologist:** correct and resubmit a returned order; repeat verification if required.
12. `[PROCESS]` **Laboratory user:** when a test is sent to an outside lab, record it as referred; upload the returned result/file when it comes back, then release through the applicable pathway.
13. `[OUTPUT]` **System:** patient opens **Laboratory** / **Lab results**, views released values, remarks and attached file, and can print or save PDF; doctor sees results in **Lab Results** and reviews the complete request for interpretation.
14. `[PROCESS]` **Doctor — `doctor/lab-review-actions.php`:** once all results in the request are released, add/confirm interpretation; the patient then sees that interpretation.
15. `[END]` **System:** request/order remains available in the Patient and Doctor record views.

### E. Status changes

- `lab_orders.status`: `pending` → `accepted` on specimen collection → `for_verification` when required → `completed` on release.
- Verification return sends the result back for correction in `accepted`; outside referral uses `referred`, followed by a returned attachment/result and release.
- Request-level doctor interpretation is represented by review fields on `lab_requests`; order completion is separate from physician interpretation.

### F. Business rules and validations

- Laboratory role is separate from staff. Medical Technologists are restricted by `users.lab_section_id`; an unassigned tech can handle all sections; Pathologists can review across sections.
- A test is valid only while present in the active lab catalog; manual section must also remain active.
- Pathologist cannot verify their own result. Patient values are shown only after release; doctor's interpretation appears only after it is recorded. Automated/possible findings are not displayed as the physician's interpretation.
- Critical result flags `HH`/`LL` create a one-time warning notification to the ordering Doctor.
- HIV/confidential test notifications use generic wording rather than naming the test.

### G. Notifications sent

- New order: patient and relevant Laboratory account(s).
- Returned result: result-entering Laboratory user.
- Released result: patient and ordering Doctor; critical result: Doctor separately; completed request can generate a final request notification.
- Child notifications route to the guardian.

### H. Tables touched

`lab_requests`; `lab_orders`; `lab_results`; `lab_sections`; `lab_tests`; `lab_test_parameters`; `lab_reference_ranges` (and related catalog range tables referenced by code); `users`; `consultations`; `confinements`; `notifications`; `audit_log`.

## 8. Pharmacy prescription queue, dispensing, and patient pharmacy slip/QR

### A. Purpose

Allow dispensing staff to process doctor-issued medication lines against available unexpired stock, prevent negative stock, and inform patients when medicine cannot be supplied.

### B. Actors

Patient/guardian; Front Desk staff; inventory/dispensing staff; Pharmacist; Doctor.

### C. Trigger and preconditions

Doctor has issued a prescription against a completed consultation or discharge. Dispensing staff opens **Prescription Queue** / **Dispense Medicines**.

### D. Step-by-step flow

1. `[START]` **Dispensing staff:** open `staff/prescription-queue.php`; select a patient/prescription group. The current path does not require a patient to present the printed slip/reference.
2. `[OUTPUT]` **System:** show pending prescriptions for dispensing; do not expose stock numeric values in the Front Desk/pharmacy queue presentation.
3. `[PROCESS]` **Dispensing staff — `staff/dispense-actions.php`:** select the prescription line/quantity to dispense or a supported partial amount.
4. `[DECISION]` **System:** revalidate prescription/consultation or confinement, remaining line quantity, and stock availability. **Not available:** staff can mark a line `out_of_stock`; patient is told to buy that medicine outside; other lines remain available. **Available:** continue to deduct stock.
5. `[PROCESS]` **System:** begin transaction; guard the aggregate stock decrement so `current_stock` cannot become negative; lock eligible batch rows with `FOR UPDATE`; select non-expired batches by earliest expiry first (FEFO); decrement batch remaining units; write dispense/exit records and update prescription status.
6. `[DATA]` **System:** update `inventory_medicines.current_stock`, `medicine_batches.units_remaining`, prescription/discharge-medication status, and `medicine_exit_log`; write audit entry.
7. `[DECISION]` **System:** after deduction, has a medicine reached reorder/critical threshold? **Yes:** issue critical-stock notifications to Admin, Pharmacist and active Inventory staff as applicable. **No:** finish without that alert.
8. `[OUTPUT]` **Patient:** prescription status updates under **Prescriptions**. Patient may display a QR/reference on the portal and print a personal pharmacy slip; the print is a convenience copy, not a required dispense credential.
9. `[PROCESS]` **System:** when dispensing marks a medicine unavailable, notify patient to buy it outside; notify Pharmacist where a catalog issue requires it.
10. `[END]` **System:** remaining prescription lines stay actionable, while dispensed/out-of-stock/void lines retain their individual status.

### E. Status changes

- Prescription line: `pending` → `dispensed`, `out_of_stock`, or `void` according to action.
- A group can remain pending when any line is actionable; display group status rolls up per-line status.
- Discharge medication lines use `confinement_discharge_medications` and are also supported by the dispensing path.

### F. Business rules and validations

- Dispense quantity cannot exceed remaining prescription quantity or stock. The stock update is guarded and transactionally coordinated with FEFO batch locks.
- Expired batches are excluded from dispensing even before the expiry sweep runs.
- Numeric stock is suppressed from patient-facing counter queue text; this description does not claim that every Pharmacist inventory screen hides stock.
- `patient/print-pharmacy-slip.php` checks ownership and can print consultation or discharged confinement medication; it is not required to receive dispensing.

### G. Notifications sent

- Out-of-stock line: patient/guardian, with instruction to buy outside; relevant Pharmacist may receive a warning.
- Low/critical stock: Admin, Pharmacist and active Inventory staff according to the threshold/action path.

### H. Tables touched

`prescriptions`; `consultations`; `appointments`; `confinements`; `confinement_discharge_medications`; `inventory_medicines`; `medicine_batches`; `medicine_exit_log`; `medicine_current_prices` where price is displayed; `notifications`; `audit_log`.

## 9. Purchasing, paper purchase order, receiving inspection, and stock-in

### A. Purpose

Request replenishment, obtain pharmacist approval/return, print/export the approved request for external paper processing, then inspect and confirm deliveries before adding stock.

### B. Actors

Inventory staff; Pharmacist; Storage Inspector; supplier; external paper-procurement process; System.

### C. Trigger and preconditions

Inventory staff sees a replenishment need in **Restock Management** or receives a reorder suggestion; Pharmacist opens **Purchase Requests**; Inspector records an arriving delivery.

### D. Step-by-step flow

1. `[START]` **Inventory staff:** create a **Purchase Request** in `staff/restock-management.php`, add medicine/quantity/unit/estimated price/notes, or import a template.
2. `[PROCESS]` **System — `staff/restock-actions.php`:** validate line values and create `purchase_requests` plus `purchase_request_items`; notify Pharmacist. No stock is added.
3. `[PROCESS]` **Pharmacist — `pharmacist/purchase-requests.php`, `pharmacist/purchase-request-actions.php`:** review open request and choose **Approve** or **Return** with a required reason.
4. `[DECISION]` **Pharmacist:** approve? **Return:** set request status `rejected`, save reason/time, notify requester to submit a new request. **Approve:** set `approved`, approver/time/name, notify requester.
5. `[OUTPUT]` **Pharmacist / Inventory staff:** approved PR can be printed/exported and forwarded on paper outside GabayMed. There is no in-system electronic supplier PO handoff in the active flow. Purchase requests cannot be cancelled in the current action endpoint.
6. `[INPUT/OUTPUT]` **Storage Inspector:** when delivery arrives, open **Inspect Deliveries** and select the approved PR; transcribe PO number from the paper PO, supplier, delivery receipt/invoice, delivery date, checklist and line quantities/conditions. Capture expiry from box scan or month/year label, manufacturer lot and GTIN/product code where available.
7. `[PROCESS]` **System — `staff/inspection-actions.php`, `includes/inspections.php`, `includes/expiry_scan.php`:** calculate outstanding/requested/received/variance, accepted/rejected quantities by condition, validate expiry/shelf-life and lot-expiry consistency; save as draft or send to Pharmacist.
8. `[DECISION]` **Storage Inspector:** send-ready? **No:** show blockers; save draft or correct line data. **Yes:** mark inspection `waiting`, create an IAR number and notify active Pharmacists.
9. `[PROCESS]` **Storage Inspector:** print the IAR (`staff/print-iar.php`) if needed; the IAR is an internal receipt record based on inspection, not an electronic PO.
10. `[PROCESS]` **Pharmacist — `pharmacist/receipts-to-confirm.php`, `includes/inspections.php`:** review inspection/IAR; confirm or return with a correction note.
11. `[DECISION]` **Pharmacist:** return? **Yes:** inspection becomes `returned`; Inspector is notified and fixes/resends it. **No:** confirm within a transaction.
12. `[PROCESS]` **System:** on confirmation, create stock batch(es), add only accepted units to `medicine_batches` and `inventory_medicines.current_stock`, update PR item quantities received and batch/expiry/price details, and close linked PO/receipt state only when nothing remains outstanding.
13. `[DECISION]` **System:** accepted amount satisfies all PR quantities? **No:** keep PR available as partial delivery for remaining quantities. **Yes:** mark receiving complete.
14. `[END]` **System:** notify Inspector that stock is in; include receipt in inspection history and available inventory reports.

### E. Status changes

- Purchase request: `open` → `approved` or `rejected` (UI label **Returned** for `rejected`).
- Inspection: `draft` → `waiting` → `confirmed`, or `waiting` → `returned` → corrected/resubmitted.
- PR receiving stage can be waiting for PO, awaiting delivery, partial, inspecting, or returned as derived from PR and inspection records.
- `purchase_requests` is not cancelled through the current action endpoint.

### F. Business rules and validations

- Approved request is printed/exported and forwarded on paper outside GabayMed; do not draw a system transmission to a purchaser/supplier.
- Date must be within current year through today; submitted delivery requires PO number, supplier, delivery receipt number and every checklist item.
- Each submitted accepted line must have valid expiry source/date, within configured shelf life; expired accepted stock is blocked. Same manufacturer lot cannot conflict on expiry. Partial delivery quantities are tracked.
- Conditions adding stock are Good, Outer box damaged/contents OK, and Short expiry. Damaged/broken, leaking/spoiled, broken seal, expired/near expiry, cold-chain broken, no label, wrong item, and wrong strength/form add zero.
- Pharmacist confirmation is the stock-in boundary; saving/sending inspection never credits stock.
- **UNCLEAR:** the paper purchase order/supplier issue is outside the code; the code records the paper PO number and supplier at inspection, but does not establish who issues it or their external process.

### G. Notifications sent

- New PR: Pharmacist.
- PR approve/return: requesting Inventory staff.
- Inspection sent: active Pharmacists.
- Inspection confirmed/returned: Storage Inspector.

### H. Tables touched

`purchase_requests`; `purchase_request_items`; `medicine_units`; `inspections`; `inspection_items`; `purchase_orders` where receipt confirmation updates an existing PO; `restock_batches`; `medicine_batches`; `inventory_medicines`; `users`; `notifications`; `audit_log`.

## 10. Donations and medicine packaging

### A. Purpose

Record donated medicines using the same inspection/confirmation gate as purchased stock, while maintaining box/strip-to-piece conversions for receiving and dispensing.

### B. Actors

Donor; Storage Inspector; Pharmacist; System.

### C. Trigger and preconditions

Storage Inspector receives donated medicine and opens **Receive Donations**; Pharmacist reviews the resulting IAR.

### D. Step-by-step flow

1. `[START]` **Storage Inspector:** open `staff/receive-donations.php`; select medicines from the inventory catalog.
2. `[INPUT/OUTPUT]` **Storage Inspector:** enter donor, deed/reference, received date, checklist, received packaging quantities, expiry, lot/code and condition.
3. `[PROCESS]` **System — `staff/inspection-actions.php`:** validate medicines and quantities; convert boxes/strips/pieces to base units; check expiry source, shelf life and duplicate lot constraints. Donation is saved as `type='donation'` inspection.
4. `[DECISION]` **Storage Inspector:** save draft or send? **Draft:** no pharmacist action and no stock credit. **Send:** require donor reference/date/checklist, at least one medicine, positive submitted quantities and at least one accepted quantity; set inspection `waiting`.
5. `[OUTPUT]` **System:** assign IAR; notify Pharmacists.
6. `[PROCESS]` **Pharmacist:** confirm or return the donation IAR. Return routes it back to Inspector; confirmation credits only accepted quantities and records donor notes/batch information.
7. `[PROCESS]` **Storage Inspector — `staff/packaging.php`, `staff/packaging-actions.php`:** configure units per box/strip and labels for a catalog medicine.
8. `[DATA]` **System:** save conversion fields on `inventory_medicines`; stock remains represented in base pieces/units, not boxes.
9. `[END]` **System:** confirmed donation is visible in stock; batch is marked as donated.

### E. Status changes

Donation inspection: `draft` → `waiting` → `confirmed`, or `waiting` → `returned` → corrected/resubmitted.

### F. Business rules and validations

- A donation has no PR; its inspection stores donor and deed/reference. One shared `STK-#####` donation batch number is assigned on confirmation; manufacturer lot is a separate field.
- Condition determines accepted units. Good lines with expiry under 12 months are automatically flagged short-expiry, which still adds stock under the inspected condition rule.
- Packaging box size cannot be 1; a strip requires a box, strip size must be greater than 1, smaller than box size, and divide box size evenly. Unit counts are bounded.

### G. Notifications sent

- Donation submitted: active Pharmacists.
- Confirmed/returned: Inspector.

### H. Tables touched

`inventory_medicines`; `inspections`; `inspection_items`; `restock_batches`; `medicine_batches`; `notifications`; `audit_log`.

## 11. Inventory Count, review, recount, and RPCI

### A. Purpose

Reconcile shelf quantities with system stock through assigned staff counts and Pharmacist review; retain a report of the confirmed reconciliation.

### B. Actors

Pharmacist; Inventory staff; System.

### C. Trigger and preconditions

Pharmacist opens **Inventory Count** and creates/assigns a count batch to active Inventory staff. A due-date reminder may appear while staff work.

### D. Step-by-step flow

1. `[START]` **Pharmacist:** choose medicines, staff assignee, notes and due date; assign in `pharmacist/inventory-count.php`.
2. `[PROCESS]` **System:** create `inventory_count_batches` and `inventory_count_items`; default due date is assignment date +7 days. Reject a medicine already in another open count.
3. `[OUTPUT]` **Inventory staff:** see the assigned count, expected medicine list and due date in `staff/inventory-count.php`.
4. `[INPUT/OUTPUT]` **Inventory staff:** physically count all listed medicine; enter each count and optionally save progress.
5. `[DECISION]` **System — `includes/inventory_count_rules.php`, `staff/inventory-count-actions.php`:** pending count past due? **Yes:** block save/submit and instruct staff to ask Pharmacist for extension. **No:** permit progress save and submission.
6. `[DECISION]` **Inventory staff:** are all lines counted? **No:** reject submission with remaining count; **Yes:** snapshot current `inventory_medicines.current_stock` into `expected_count` at submit and set batch `submitted`.
7. `[OUTPUT]` **System:** notify assigning Pharmacist that count is ready for review.
8. `[PROCESS]` **Pharmacist — `pharmacist/inventory-count-actions.php`:** compare staff count with stock snapshot; enter final count/remarks and confirm, or request recount.
9. `[DECISION]` **System:** is submitted count within seven days? **No:** mark as stale/too old to confirm; Pharmacist must request a recount. **Yes:** confirm/recount/extend/cancel according to action.
10. `[PROCESS]` **System on confirm:** reconcile each medicine's current stock, record adjustment batch entries, set count confirmed and create `inventory_count_reports`.
11. `[OUTPUT]` **Pharmacist:** print/export RPCI using `pharmacist/print-rpci.php`.
12. `[PROCESS]` **System:** Pharmacist may extend the due date of a pending batch, cancel a pending batch, or request recount; recount resets selected/all counts and returns batch to pending with a new due date.
13. `[END]` **System:** confirmed inventory count remains available in count/report history.

### E. Status changes

- Stored batch: `pending` → `submitted` → `confirmed`; pharmacist recount returns submitted to `pending`; pharmacist can cancel a pending count.
- Derived display states: `overdue` for pending after due date; `stale`/“Too old to confirm” for submitted later than seven days. These are derived, not separate stored status values.

### F. Business rules and validations

- Default due date is assigned date +7 days; staff cannot save or submit after it.
- Pharmacist must confirm within seven days of staff submission; stale count requires recount.
- One medicine may only appear in one open (`pending`/`submitted`) count.
- Review uses the `expected_count` stock snapshot taken on submission, not assignment, so interim stock movements do not become false variance.
- Due-date reminder helper runs from page requests; no cron process was found.

### G. Notifications sent

- Staff submission: assigning Pharmacist.
- Pharmacist due-date extension/cancel/recount: assigned Inventory staff.
- Due-date reminder: assigned Inventory staff, with warning when due/overdue as configured.

### H. Tables touched

`inventory_count_batches`; `inventory_count_items`; `inventory_count_reports`; `inventory_medicines`; `medicine_batches`; `medicine_exit_log`; `users`; `notifications`; `audit_log`.

## 12. Expiry, reorder/critical stock, price updates, and inventory reporting

### A. Purpose

Keep expired stock out of usable quantities, provide stock/reorder insights, record pharmacist price revisions, and expose inventory/reporting outputs.

### B. Actors

Pharmacist; Inventory staff; Admin; System; supplier (paper/exported material only).

### C. Trigger and preconditions

Pharmacist/staff/admin pages that include the expiry sweep load; Pharmacist opens **Expired Medicines**, **Expiry Tracking**, **Reorder Insights**, or **Medicine Price Update**.

### D. Step-by-step flow

1. `[START]` **System:** a page needing current stock calls `includes/expiry_sweep.php`.
2. `[PROCESS]` **System:** lock batches with positive remaining units whose expiry date is before today; move their units to expired units, set remaining to zero, lower aggregate medicine stock, and write audit entries. Expiry date itself remains usable through that date.
3. `[OUTPUT]` **System:** notify Pharmacists of batches removed; show those quantities in **Expired Medicines**. Dispensing separately excludes expired batches.
4. `[PROCESS]` **Pharmacist / Inventory staff:** open **Expiry Tracking** or **Reorder Insights** to review expiry dates, near-expiry batches, current stock and reorder information.
5. `[DECISION]` **System:** stock is at/below reorder point? Reorder point is recent average daily usage × configured lead time × safety factor; if no recent use, use minimum stock. Out-of-stock is critical.
6. `[OUTPUT]` **System:** show critical-stock popup once per sign-in for Pharmacist/Inventory staff (first portal page with critical stock); show all affected medicines in Reorder Insights/Restock Management; create bell notices for newly critical stock when dispensing causes threshold crossing.
7. `[PROCESS]` **Inventory staff / Pharmacist:** use reorder insight or CSV/XLSX template to prepare Purchase Request (workflow 9); that step does not itself add stock.
8. `[PROCESS]` **Pharmacist — `pharmacist/consumption-report.php`:** choose year/month/day view and optional prescription/discharge source; read dispense quantities from `medicine_exit_log`, grouped by medicine and period.
9. `[OUTPUT]` **Pharmacist:** view totals, averages, dispense/patient counts as applicable; download CSV or open the print-ready report and save as PDF.
10. `[PROCESS]` **Pharmacist — `pharmacist/medicine-price-update-actions.php`:** in an eligible configured pricing period, download template or upload CSV/XLSX; preview matching by Medicine ID; confirm a valid price update.
11. `[DECISION]` **System:** outside allowed update month, already run for the period, bad file/row, or invalid price? **Yes:** refuse/flag preview; **No:** transactionally compute selling price at unit price ×1.30, update current prices, price history, update-run and schedule completion.
12. `[OUTPUT]` **Pharmacist/Admin:** use Admin inventory/report pages for inventory, batches, issued stock, procurement and exportable reports.
13. `[END]` **System:** audit and price/stock histories remain queryable for later reporting.

### E. Status changes

- Expired batch retains history (`expired_units`, `expired_at`) while `units_remaining` becomes zero.
- Price run is recorded; current price and price history are updated together. Eligibility is limited to configured months and once per eligible period.

### F. Business rules and validations

- Expiry sweep is request-triggered, not a cron job. It processes each request at most once.
- Critical = current stock at/below reorder point; reorder point uses last-30-day usage, default lead time and safety percentage; no-use fallback is `minimum_stock`.
- Price import matches by Medicine ID; optional medicine-name mismatch flags for verification but ID is authoritative. New unit price must be >0; max 500 rows; price is computed server-side as cost ×1.30.
- The default price-update period is June and October in the reviewed helper; actual settings are Admin-editable.

### G. Notifications sent

- Expiry sweep: Pharmacists.
- Newly critical stock: Admin, Pharmacist, Inventory staff as applicable.

### H. Tables touched

`medicine_batches`; `inventory_medicines`; `medicine_exit_log`; `system_settings`; `medicine_current_prices`; `medicine_price_update_runs`; `medicine_price_update_schedule`; `medicine_price_history`; `medicine_exit_log`; `prescriptions`; `confinement_discharge_medications`; `notifications`; `audit_log`.

## 13. Patient portal records, lab results, prescription print, confinement, and public visit lookup

### A. Purpose

Show the patient their own and permitted linked-child records, allow printing/retrieval of completed visit results, and provide a signed-reference fallback for patients without online accounts.

### B. Actors

Patient/guardian; Doctor; Laboratory; public visitor with a valid visit reference and last name.

### C. Trigger and preconditions

Patient signs in and opens Home, **Appointment History**, **Prescriptions**, **Laboratory**, or **My Confinement**; a guest may open **Look Up Your Visit** without logging in.

### D. Step-by-step flow

1. `[START]` **Patient:** open patient Home (`patient/dashboard.php`), **Appointment History**, **Prescriptions**, **Laboratory**, or **My Confinement**.
2. `[PROCESS]` **System:** use session patient ID and `family_people()` to limit data to self and linked children. A patient cannot select another person's ID to view their records.
3. `[OUTPUT]` **System:** Home panels link to upcoming appointments, medicines to pick up, lab results and missed visits; show a QR/reference for the next appointment and family context where applicable.
4. `[PROCESS]` **Patient:** open **Prescriptions** or **Laboratory**, optionally filter by person, then select a record.
5. `[OUTPUT]` **System:** show prescription lines and per-line dispense status; show lab order status; patient may print pharmacy slip, lab order or released lab result. Released lab values and attached results are shown after release; doctor interpretation appears only after physician review.
6. `[PROCESS]` **Patient:** for active confinement, view current stay details and progress-note timeline; after discharge, view past stays and discharge medicines.
7. `[INPUT/OUTPUT]` **Public visitor:** open `patient/lookup-visit.php` from the public **Track My Visit / Look Up Your Visit** link; enter appointment reference number and patient last name.
8. `[DECISION]` **System:** reference parses and signature verifies, last name matches, and visit has a completed consultation? **No:** display a generic invalid/mismatch/not-yet-completed message. **Yes:** display date, department, doctor, findings/notes and prescription summary.
9. `[DATA]` **System:** lookup is read-only; it queries appointment, patient, department, doctor, latest consultation and prescription records.
10. `[END]` **Patient/Public:** view or print the appropriate result from authenticated record pages; public lookup has no login and does not expose an uncompleted visit.

### E. Status changes

Read-only workflow; no appointment/lab/prescription/confinement status is changed by viewing or printing.

### F. Business rules and validations

- Public visit lookup requires both a valid signed appointment reference and matching last name; current public lookup rejects the short legacy signature.
- Public lookup is for completed consultations only; a visit without consultation findings is not displayed.
- Patient lab results require family ownership and display values only for completed/released orders.
- Pharmacy slip supports consultation prescriptions or discharged confinement medication and verifies ownership; active confinement cannot print discharge medication.
- Confinement has no originating-appointment foreign key in the code-observed queries; do not infer a link by date.

### G. Notifications sent

Viewing/printing does not send notifications. Underlying lab release, prescription, appointment, and confinement events are covered above.

### H. Tables touched

`users`; `appointments`; `departments`; `consultations`; `prescriptions`; `lab_requests`; `lab_orders`; `lab_results`; `confinements`; `confinement_notes`; `confinement_discharge_medications`.

## 14. Notifications bell: event producers and recipient behavior

### A. Purpose

Persist role-targeted in-app messages and expose an unread count, notification list, and read/mark-all-read actions.

### B. Actors

All authenticated roles; System.

### C. Trigger and preconditions

A business workflow calls `create_notification()`; the signed-in user opens the bell panel or invokes its API.

### D. Step-by-step flow

1. `[START]` **System:** business event calls `includes/notifications.php::create_notification()`.
2. `[PROCESS]` **System:** if recipient is a linked child without password, redirect notification to guardian and prefix the message with child's first name.
3. `[DATA]` **System:** insert `recipient_id`, message, relative link, type and read-state defaults into `notifications`.
4. `[INPUT/OUTPUT]` **User:** open the role portal bell; request list, unread filter, count, mark one read, or **Mark all as read** through the role's `includes/notifications_api.php`.
5. `[PROCESS]` **System:** scope every query/update to the signed-in recipient; list 15 newest at a time; calculate time/category labels; mark individual or all notifications read.
6. `[DECISION]` **System:** action supported? **No:** return HTTP 400 unknown action. **Yes:** return notification data and current unread count.
7. `[END]` **User:** click a notification link to open its related page, or close the panel.

### E. Status changes

`notifications.is_read`: `0` → `1` on mark one/mark all. Notification category is derived from message/link and is not a separate stored business state.

### F. Business rules and validations

- List is limited to the recipient; list endpoint returns 15 with offset and a `has_more` indicator.
- Types include info, success, warning, critical. Categories include appointment, account, lab, prescription, purchase, delivery, count, stock, confinement, schedule, surgery, general.

### G. Notifications sent

Principal producers found in current code:

| Event | Recipient(s) |
|---|---|
| Online appointment created / walk-in booked | Patient and assigned Doctor |
| Existing appointment checked in | Patient and assigned Doctor |
| Patient cancellation | Patient and assigned Doctor |
| No-show / account blocked at strike limit | Patient |
| Schedule conflict or doctor unavailability | Affected patients and active Front Desk staff |
| New online sign-up waiting for ID review | Active Front Desk staff |
| Purchase request created / approved / returned | Pharmacist / requesting Inventory staff |
| Delivery or donation inspection sent / confirmed / returned | Pharmacist / Storage Inspector |
| Lab request created | Patient and Laboratory users who can handle its sections |
| Lab result returned / released / critical | Result-entering Laboratory user / patient and doctor / ordering doctor |
| Follow-up schedule or cancellation | Patient |
| Confinement/discharge | Patient or guardian and other recipients explicitly named by the process |
| Prescription line out of stock | Patient; Pharmacist in applicable catalog-gap case |
| Critical stock / expired batch | Admin, Pharmacist, Inventory staff, or Pharmacist as applicable |
| Inventory count submitted / due-date changes / reminder | Assigning Pharmacist / assigned Inventory staff |
| Surgery schedule action | Doctor recipient(s) specified by action |

Email is separate from bell notifications: sign-up codes, account-ready/rejection, reset codes/password-change notices, and appointment-cancellation email use SMTP.

### H. Tables touched

`notifications`; `users` (role/guardian/recipient lookup); event-specific source tables; `audit_log` for separately audited actions.

## 15. Admin: users, schedules, lab catalog, system settings, reports, audit, census

### A. Purpose

Configure users and hospital workflow parameters, maintain clinical scheduling/catalog data, and view operational and audit reports.

### B. Actors

Admin; Doctors; Laboratory; Pharmacist; Front Desk/Inventory staff; Patient; System.

### C. Trigger and preconditions

Admin signs in and lands on Admin Home, then opens one of the Admin portal pages.

### D. Step-by-step flow

1. `[START]` **Admin:** open Admin Home (`admin/dashboard.php`) and choose a stat panel/sidebar destination.
2. `[PROCESS]` **Admin — User Management (`admin/user-management.php`, `admin/user-management-actions.php`):** create or edit a user; select a permitted role/staff type; enter profile, contact and role-specific fields; set credentials as applicable. New/changed passwords use the shared 8–72 character, uppercase, number and special-character rule.
3. `[DECISION]` **System:** duplicate phone/email/username/doctor PRC or invalid role-specific values? **Yes:** reject with field error. **No:** insert/update `users`.
4. `[PROCESS]` **Admin:** activate/deactivate, block/unblock where permitted, archive/restore, or reset a user's password from User Management. Each action is server-side role checked and audited where applicable.
5. `[PROCESS]` **Admin — Doctor Schedules (`admin/doctor-schedule.php`, `admin/doctor-schedule-actions.php`):** create/edit/archive recurring weekly doctor schedule periods, toggle status, publish; view monthly schedule calendar. Schedule conflict handling follows workflow 6.
6. `[PROCESS]` **Admin — Lab Tests (`admin/lab-tests.php`, `admin/lab-tests-actions.php`, `admin/lab-test-ranges.php`):** create/edit/activate/deactivate catalog tests and define test parameters/reference ranges used by Laboratory result entry.
7. `[PROCESS]` **Admin — System Settings (`admin/system-settings.php`):** change configurable scheduling, no-show/cancellation, login-security, reorder/stock and other supported settings. Shared helpers read these values at runtime.
8. `[PROCESS]` **Admin — Reports:** open `admin/reports.php`, `admin/hospital-reports.php`, `admin/inventory-reports.php`, and report print/export pages; choose available period/filter and view or export report data.
9. `[PROCESS]` **Admin — Audit Trail:** review `audit_log` entries recording actor, role, patient where relevant, action, module and details. Audit writes are best-effort and do not undo an otherwise successful action.
10. `[PROCESS]` **Admin — Hospital Census (`admin/hospital-census.php`):** inspect current confinement records, patient, attending doctor, room, doctor department and confinement notes; search patient records as supported.
11. `[DATA]` **System:** read/write the module tables below; reports are read-only outputs unless a report action explicitly exports/prints.
12. `[END]` **Admin:** return to Admin Home or continue with another module.

### E. Status changes

- Users: active flag/status, block state, archive timestamp, account status and role/staff type change through User Management.
- Doctor schedules: active/inactive and effective periods.
- Lab tests/parameters/ranges: active/inactive and catalog content.
- System settings: configured key/value settings update; specific setting names are listed in the workflows that consume them.

### F. Business rules and validations

- User role and staff subtype are server-side restrictions; Front Desk, Inventory and Storage Inspector are distinct staff subtypes.
- Doctor/lab users require their relevant professional registration fields in applicable forms; uniqueness checks apply to contact and licensing values where implemented.
- Schedule changes can make existing visits invalid; conflict handling/notifications follow workflow 6.
- System settings are the source of current thresholds and windows; values stated elsewhere as defaults are fallbacks, not a claim that the current DB holds those defaults.

### G. Notifications sent

Admin settings and report viewing do not inherently send bell notifications. Specific user/schedule/lab/stock actions can trigger notifications listed in the corresponding workflows.

### H. Tables touched

`users`; `departments`; `doctor_weekly_schedules`; `doctor_schedule_overrides`; `lab_sections`; `lab_tests`; `lab_test_parameters`; `lab_reference_ranges`; `system_settings`; `audit_log`; `confinements`; `confinement_notes`; report-source tables; `notifications` where an action explicitly creates one.

## 16. Public landing page and Track My Visit

### A. Purpose

Present current public hospital/system information and allow a guest to look up a completed visit without signing in.

### B. Actors

Public visitor/patient; System; hospital contact information source.

### C. Trigger and preconditions

Visitor opens `index.php`; for a visit lookup, the person must know the signed appointment reference and patient's last name.

### D. Step-by-step flow

1. `[START]` **Public visitor:** open the landing page.
2. `[PROCESS]` **System — `index.php`:** read active departments/doctors, active Laboratory sections/tests and configured booking window; display public information and portal features. If live queries fail, the landing page has static fallback content.
3. `[INPUT/OUTPUT]` **Public visitor:** choose Sign In, Create an Account, or **Track My Visit / Look Up Your Visit**.
4. `[PROCESS]` **System — `patient/lookup-visit.php`, `includes/reference_number.php`:** parse and verify signed reference, fetch the appointment, match last name and require a completed consultation.
5. `[DECISION]` **System:** checks pass? **No:** show invalid reference, mismatch, no visit, or consultation-not-completed message. **Yes:** show visit date, department, doctor, findings/notes and prescribed medicine summary.
6. `[END]` **Public visitor:** see only the matching completed visit summary or return to the landing page.

### E. Status changes

Read-only; no status changes.

### F. Business rules and validations

- Reference format is `GM-YYYY-NNNNNN-<32 hex characters>` for current references; signed with HMAC and checked against appointment ID/creation time.
- Public lookup checks last name and rejects legacy short signatures; it does not show records before consultation completion.
- Landing-page active department/test lists are dynamic; fallback content is display-only if the query path fails.

### G. Notifications sent

None.

### H. Tables touched

Landing page reads `departments`, `users`, `lab_sections`, `lab_tests`, `system_settings`; visit lookup reads `appointments`, `users`, `departments`, `consultations`, `prescriptions`.

# DFD section

## Level 0: context diagram

**Process P0 — GabayMed Online Appointment and Pharmacy Inventory Management System**

| External entity | Data flow into P0 | Data flow out of P0 |
|---|---|---|
| Patient | Registration details, login/reset request, ID upload, appointment symptoms/booking/cancellation, family details, visit reference + last name, lab/prescription/confinement requests to view | Sign-up/reset emails via SMTP, booking reference/QR, appointment/check-in/no-show notices, lab and prescription status/results, visit summary, confinement/follow-up information |
| Parent/guardian booking for a child | Child identity/relationship, child's appointment request, record selection | Child appointment/record notices routed to guardian; child appointment and clinical record views |
| Front Desk staff | ID review/approval/rejection, existing-appointment check-in, walk-in patient/booking details, priority ID verification, patient search | ID-review queue, appointment/priority information, check-in eligibility/queue, walk-in slot options, schedule-conflict notices |
| Doctor | Consultation findings/outcome, diagnoses, prescription, lab request, follow-up, schedule override, confinement/discharge, lab interpretation, surgery schedule actions | Today's Patients queue, patient history, schedule/conflict list, lab results, prescription/lab request status, action confirmations |
| Laboratory — Medical Technologist | Specimen acceptance, result values/remarks/files, correction/resubmission, outside referral result | Section-scoped queue, test/reference data, returned-result requests, patient/order details |
| Laboratory — Pathologist | Verification/release/return decision | Results awaiting verification, entered result data and correction context |
| Pharmacist | Purchase request decisions, receipt confirmation/return, count assignment/review, catalog/price/expiry actions | Purchase requests, IAR inspection details, count variances, stock/reorder/expiry reports, critical-stock notices |
| Inventory staff | Restock request, physical inventory count and submission | Reorder insights, assigned count, due reminders, PR approval/return, stock status |
| Storage Inspector | Delivery/donation inspection, PO/supplier/DR data from paper, quantities, expiry/lot/code/condition, packaging configuration | Approved-PR receiving queue, inspection/IAR, returned inspection correction request, confirmation/stock-in status |
| Admin | User, schedule, lab catalog, system-setting and report queries/updates | Admin Home metrics, user/schedule/catalog controls, reports, hospital census, audit trail |
| Supplier / external paper-procurement process | Delivery and paper supporting documents are presented to staff; there is no application-level electronic PO request/response in the active flow | Printed/exported approved Purchase Request / purchase paperwork is taken outside the system |
| Email / SMTP service | Delivery result for outgoing messages (success/failure) | Sign-up code, account-ready/rejection email, password reset/change email, appointment cancellation email |
| Outside laboratory | Returned external test result/file is supplied to Laboratory staff; no automatic integration was identified | Test referred outside / paper or other out-of-system referral information |

## Level 1: main processes and stores

Store identifiers below are expanded in the data-store list.

| Process | Inputs | Outputs | Data stores read/written |
|---|---|---|---|
| **1.0 User & Account Management** | Patient/staff sign-up, ID files, verification code, credentials, reset request, Admin user changes | Account approval/rejection, login session/role route, reset email, role-specific access | D1 users, D2 registration_requests, D3 password_resets, D4 login_device_attempts, D6 notifications, D7 audit_log |
| **2.0 Appointment Management** | Patient/guardian symptoms, person, date window, slot, cancellation reason; Doctor schedule inputs | Department/doctor/slots, confirmed booking/reference/QR, cancellation and schedule notices | D1 users, D5 departments, D9 appointments, D10 weekly schedules, D11 overrides, D12 reschedule history, D13 system_settings, D6 notifications |
| **3.0 Front Desk & Queue** | Reference/name/mobile lookup, check-in, ID/priority proof, walk-in registration and booking | Admitted existing appointment, booked walk-in, queue visibility, no-show/blocked result | D1 users, D9 appointments, D5 departments, D10 schedules, D11 overrides, D13 system_settings, D6 notifications, D7 audit_log |
| **4.0 Consultation & Care Planning** | Checked-in patient, findings, diagnosis, prescriptions, labs, follow-up, confinement/discharge/surgery | Completed visit, prescription, lab request, follow-up appointment, confinement/discharge, interpretation | D1 users, D9 appointments, D14 consultations, D15 diagnoses, D16 consultation_diagnoses, D17 diagnosis_medicines, D18 diagnosis_lab_tests, D19 prescriptions, D20 follow_ups, D21 confinements, D22 confinement_notes, D23 confinement_discharge_medications, D24 surgery_schedules, D25 lab_requests, D26 lab_orders |
| **5.0 Laboratory** | Doctor lab request; specimen acceptance; values/remarks/files; verify/return; external result | Section queue, returned correction, released results, critical-value notice, doctor interpretation | D25 lab_requests, D26 lab_orders, D27 lab_results, D28 lab_sections, D29 lab_tests, D30 lab_test_parameters, D31 lab_reference_ranges, D1 users, D6 notifications |
| **6.0 Pharmacy & Dispensing** | Prescription queue, dispense/partial/out-of-stock action, pharmacist catalog/price actions | Dispensed medication, patient out-of-stock notice, pharmacy slip, price list | D19 prescriptions, D23 discharge medications, D32 inventory_medicines, D33 medicine_batches, D34 medicine_exit_log, D35 price tables, D6 notifications, D7 audit_log |
| **7.0 Purchasing & Receiving** | Restock request, pharmacist decision, paper PO/delivery, inspector IAR, pharmacist confirmation, donation | Approved/returned PR, printed/exported paperwork, IAR, stock batches, partial receiving status | D36 purchase_requests, D37 purchase_request_items, D38 inspections, D39 inspection_items, D40 purchase_orders (where referenced), D41 restock_batches, D32 inventory_medicines, D33 medicine_batches, D6 notifications |
| **8.0 Inventory Count & Stock Control** | Count assignment, shelf counts, due-date changes/recount, expiry and price updates | Confirmed stock reconciliation/RPCI, expiry/reorder reports, critical alerts, price history | D42 inventory_count_batches, D43 inventory_count_items, D44 inventory_count_reports, D32 inventory_medicines, D33 medicine_batches, D34 medicine_exit_log, D35 price tables, D46 medicine_price_update_schedule, D13 system_settings, D6 notifications, D7 audit_log |
| **9.0 Administration, Reports & Notifications** | Admin user/schedule/catalog/settings changes; bell list/read actions; report requests | Reports/census/audit view, role-specific notifications and unread counts | D1 users, D5 departments, D6 notifications, D7 audit_log, D10–D13 schedules/settings, report-source tables |

## Level 2: Process 2.0 Appointment Management

| Sub-process | Flow |
|---|---|
| **2.1 Identify booking person** | Patient session + optional child ID → check self/guardian relationship in D1 users → reject unrelated person or continue. |
| **2.2 Validate eligibility** | Check blocked/confined status and active appointment in D1/D9 → refuse if ineligible or already booked. |
| **2.3 Match symptoms** | Symptom keys + sex/age → symptom catalog → department lookup in D5 → no department/doctor message or matched department. |
| **2.4 Auto-assign Doctor** | Active doctors in D1/D5 → count booked appointments in D9 → choose least-busy doctor with open slot. |
| **2.5 Resolve availability** | Read D10 weekly schedules + D11 overrides + D13 booking settings; generate valid dates/slots, duration, lunch break and capacity. Return grid or no-availability result. |
| **2.6 Confirm booking** | Patient-selected slot → repeat all validation → insert `confirmed` appointment in D9; return signed reference/QR and notify patient/Doctor via D6. |
| **2.7 Cancel booking** | Patient-owned active appointment + required reason → evaluate D13 late window → set D9 `cancelled`, store reason, increment D1 late-cancel count if late, notify patient/Doctor via D6 and email where address exists. |
| **2.8 Detect missed appointment** | Front Desk page trigger → read D9 unchecked active appointments and D13 grace/strike settings → set `no_show`, update D1 count/block status, notify patient via D6. |

## Level 2: Process 5.0 Laboratory

| Sub-process | Flow |
|---|---|
| **5.1 Create request** | Doctor's consultation/inpatient order + patient + source → validate active tests in D29 → insert one numbered request in D25. |
| **5.2 Create and route tests** | One D26 order per requested test; derive section from D29/catalog or validated override in D28; unassigned tests follow the shared visibility rule. |
| **5.3 Notify and queue** | Send one request notice to patient and relevant Laboratory users via D6; display orders by section/role from D26/D28/D1. |
| **5.4 Collect specimen** | Laboratory accepts/collects specimen → D26 status `pending` to `accepted`; record collection state. |
| **5.5 Enter result** | Technologist enters result values/remarks/file; use D30 parameters and D31 ranges; persist result rows in D27. |
| **5.6 Verify or return** | If verification required, D26 becomes `for_verification`; Pathologist reviews; return for correction to `accepted` or release. User cannot verify their own entry. |
| **5.7 Release result** | Set D26 `completed` with release actor/time; update patient blood type when applicable; notify patient/Doctor and alert Doctor once for critical flags. |
| **5.8 Doctor interpretation and patient output** | Doctor records request interpretation in D25 after required tests released; patient/guardian views result and interpretation; print/PDF output is generated from released data. |
| **5.9 Outside referral** | Laboratory records referral (`referred`); external lab returns values/file out-of-band; staff upload/record and release through the system. No electronic outside-lab connection was found. |

## Level 2: Process 7.0 Purchasing & Receiving

| Sub-process | Flow |
|---|---|
| **7.1 Create Purchase Request** | Inventory staff enters/imports lines → validate quantities/units → write D36/D37 `open`; notify Pharmacist. |
| **7.2 Pharmacist decision** | Pharmacist approves (`approved`) or returns (`rejected` plus reason) in D36; notify requesting staff. |
| **7.3 Paper procurement handoff** | Print/export approved request and forward it outside GabayMed. Supplier/paper purchasing steps are not an electronic P0/P7 transaction. |
| **7.4 Receive and inspect** | Delivery arrives with paper PO/DR/invoice → Inspector transcribes details, checklist, quantities, condition, box-derived expiry/lot → write D38/D39 as draft or `waiting`. |
| **7.5 Pharmacist receipt decision** | Pharmacist reviews IAR: return inspection (`returned`) to Inspector, or confirm from `waiting`. |
| **7.6 Credit stock transactionally** | Lock receipt; create D41 restock record; for each accepted line create/update D33 batch and increment D32 aggregate stock; update D37 quantity received and optional D40 PO state. |
| **7.7 Partial or complete delivery** | Compare accepted cumulative quantity with PR requested quantity; leave approved PR awaiting/partial until all requested quantities are received; close receipt when complete. |
| **7.8 Donation path** | Inspector enters donor/deed instead of PR/PO, creates D38 `type='donation'`; same condition and confirmation gates; on confirmation credit D32/D33 with donated source and shared donation batch identity. |

## Data-store list

**Important:** these are table identifiers found in code SQL. Because migration files and a live schema connection were unavailable, exact existence/current columns were not verified in this review.

| D# | Table | What it holds / typical code-observed fields |
|---|---|---|
| D1 | `users` | Accounts, role/staff type, patient/guardian relationship, profile, status, login counters, priority and professional-license fields |
| D2 | `registration_requests` | Pending sign-up fields, hashed email code, ID file metadata, verification/review state and reviewer |
| D3 | `password_resets` | User, hashed reset code, expiration, attempts and used timestamp |
| D4 | `login_device_attempts` | Remote-address key, failed attempts, lockout and last attempt |
| D5 | `departments` | Department name/status, description, default appointment duration |
| D6 | `notifications` | Recipient, message, link, type, read flag, timestamp |
| D7 | `audit_log` | User/role, optional patient, action, module, details, timestamp |
| D8 | `patient_profiles` | Extended patient profile and civil/health details |
| D9 | `appointments` | Patient/doctor/department, slot, symptoms/notes, status, source, checked-in timestamp, cancellation reason, follow-up flag |
| D10 | `doctor_weekly_schedules` | Doctor, weekday, hours, capacity, effective period, active/inactive state |
| D11 | `doctor_schedule_overrides` | Doctor/date exception, status, override hours, reason/notes |
| D12 | `appointment_reschedule_history` | Previous/new appointment schedule and reschedule actor/reason data |
| D13 | `system_settings` | Configurable key/value settings for scheduling, security, no-show/cancellation, reorder and related modules |
| D14 | `consultations` | Appointment/patient/doctor, findings, clinical notes, outcome |
| D15 | `diagnoses` | Diagnosis name, ICD-10, search terms, guidance, active/review fields |
| D16 | `consultation_diagnoses` | Diagnosis snapshot linked to a consultation and display order |
| D17 | `diagnosis_medicines` | Medicine suggestions associated with diagnoses |
| D18 | `diagnosis_lab_tests` | Lab-test suggestions associated with diagnoses |
| D19 | `prescriptions` | Consultation, patient, doctor, medicine identity/text, quantity, instructions, dispense status |
| D20 | `follow_ups` | Patient/doctor, reason/date/time/status and linked appointment |
| D21 | `confinements` | Patient, attending doctor, date, room, discharge status/date |
| D22 | `confinement_notes` | Doctor progress notes for a confinement |
| D23 | `confinement_discharge_medications` | Discharge medicine, quantity/instructions and dispensing state |
| D24 | `surgery_schedules` | Doctor surgery schedule data referenced by Doctor surgery actions |
| D25 | `lab_requests` | Request number, patient/doctor, consultation/confinement, priority and doctor review/interpretation |
| D26 | `lab_orders` | Per-test order, section, status, specimen/result/release fields and source request |
| D27 | `lab_results` | Result parameters, values, units, flags and order linkage |
| D28 | `lab_sections` | Laboratory sections and active state |
| D29 | `lab_tests` | Active test catalog, section and test code |
| D30 | `lab_test_parameters` | Structured result parameters and ordering |
| D31 | `lab_reference_ranges` | Test/parameter reference thresholds and display ranges |
| D32 | `inventory_medicines` | Medicine catalog, aggregate current/minimum stock, unit, packaging, barcode, shelf life, price/catalog properties |
| D33 | `medicine_batches` | Source, batch/lot, expiry, received/remaining/expired units, price and stock provenance |
| D34 | `medicine_exit_log` | Dispensed/deducted medicine quantities and timestamps |
| D35 | `medicine_current_prices`, `medicine_price_history`, `medicine_price_update_runs` | Current unit price, historical changes and price-update period/run audit |
| D36 | `purchase_requests` | PR number, requester, status, approval/return details and timestamps |
| D37 | `purchase_request_items` | Requested/received quantity, medicine, estimated/received price and batch links |
| D38 | `inspections` | IAR, PO/donation type, PR/donor, supplier, checklist, result, inspection/confirmation state |
| D39 | `inspection_items` | Requested/delivered/accepted/rejected amounts, condition, lot, expiry and stock-batch link |
| D40 | `purchase_orders` | PO status/receipt fields referenced in receipt-confirmation code; purchase order creation/handoff is outside the active electronic workflow |
| D41 | `restock_batches` | Stock-entry grouping/provenance for purchase or donation receipts |
| D42 | `inventory_count_batches` | Assigned count, assignee/assigner, due/submission/confirmation state and notes |
| D43 | `inventory_count_items` | Medicine, system/expected count, staff/final count and variance/remarks |
| D44 | `inventory_count_reports` | Confirmed count reconciliation report data used for RPCI output |
| D45 | `medicine_units` | Valid medicine unit names used by purchasing/import forms |
| D46 | `medicine_price_update_schedule` | Configured eligible price-update months and last-completed period |

## Data dictionary: principal data flows

| Flow name | Contents | From → To |
|---|---|---|
| Patient sign-up request | Personal/contact/address/health fields, username, password hash, ID type/number/files, consent | Patient → P1 / `registration_requests` |
| Email verification code | One-time six-digit code and verification result | SMTP → Patient → P1 |
| ID-review decision | Approve/reject, reviewer, reason, optional priority verification | Front Desk → P1 / `users` |
| Login/reset credentials | Username/email + password; reset identifier/code/new password | Patient or staff user → P1 |
| Appointment request | Patient/child identity, symptom keys, optional text/notes, desired date window and selected slot | Patient/guardian → P2 |
| Availability response | Matched department, assigned Doctor, date/time slot grid or no-availability reason | P2 → Patient/guardian |
| Appointment confirmation | Appointment reference/QR, Doctor/department/date/time | P2 → Patient/guardian and Doctor |
| Check-in/admission | Signed reference or patient search, identity and verified priority ID | Front Desk → P3 |
| Walk-in booking | New/existing patient details, guardian link if child, symptoms, chosen same-day doctor/slot | Front Desk → P3 |
| Consultation record | Findings, clinical notes, outcome, diagnosis snapshots | Doctor → P4 / `consultations`, `consultation_diagnoses` |
| Prescription order | Medicine, quantity, dosing/instructions, patient/Doctor/consultation | Doctor → P4/P6 |
| Lab request | Patient, ordering Doctor, source visit/confinement, test names, notes, sections, priority | Doctor → P5 |
| Specimen/result package | Collection state, parameter values, units, flags, remarks, attachments | Laboratory → P5 |
| Verification decision | Release or return reason and verifying Pathologist | Pathologist → P5 |
| Released lab result | Result values/remarks/file, release time, optional Doctor interpretation | P5 → Patient/guardian and Doctor |
| Purchase Request | Medicine lines, unit/quantity, estimated price, purpose/notes | Inventory staff → P7 |
| Approved PR printout | Approved requested medicines and quantities for paper handoff | P7 → external paper-procurement process/supplier |
| Delivery/IAR input | Paper PO/DR/invoice data, supplier, delivered quantities, checklist, condition, expiry and lot | Storage Inspector → P7 |
| Stock receipt | Accepted batch quantities, source, batch/lot, expiry and price | P7 → `medicine_batches` / `inventory_medicines` |
| Inventory count submission | Staff shelf counts, notes and submission timestamp | Inventory staff → P8 |
| Count reconciliation/RPCI | Expected, staff/final counts, variance and confirmation | P8 → Pharmacist/report output |
| Bell notification | Recipient, message, type, link, read status | P9/event process → user |
| Audit event | Actor/role, optional patient, action/module/details | Application process → `audit_log` |
| External laboratory result | Referred test result/file delivered out-of-band and uploaded by Laboratory | Outside laboratory → Laboratory/P5 |

## UNCLEAR items and evidence limits

1. **Database schema verification:** migration files are absent from this workspace and the live database connection was unavailable. No claim here that every referenced table/column exists in the current XAMPP schema.
2. **Forgot Password identifier mismatch:** UI text says username or email; `includes/password_reset.php::find_resettable_user()` selects `email` when the value contains `@`, otherwise `phone_number`. It does not look up `username` in the observed helper.
3. **Child turning 18:** code does not automatically detach the child, convert their account, or create login credentials. `family_children()` selects linked non-archived rows without an age condition; the guardian can continue seeing/acting for a linked adult through `family_people()` paths. A formal transition procedure is not implemented in the reviewed files.
4. **“Admitted” terminology:** Front Desk check-in sets `appointments.checked_in_at` and is shown as admitted for an existing appointment. Separately, Doctor consultation outcome includes a stored `admitted` value and a patient-facing history description (“admitted for further care”); this outcome alone does not create `confinements`. The product's preferred terminology should clarify how to label that distinct clinical outcome.
5. **Outside purchase-order lifecycle:** the system approves and prints/exports a Purchase Request; paper is forwarded outside the system. The code records PO number/supplier on inspection, but does not specify which external party issues the PO or the paper approval path.
6. **Outside laboratory handoff:** the system records referral and returned result upload; no external lab integration or definitive transport method was found.
7. **Schema detail of some ancillary modules:** the full current column sets for surgery scheduling, report-export tables, and lab range/catalog tables were not verified against migration files.
8. **Email delivery:** PHP code requests SMTP delivery through `includes/mailer.php`; actual email delivery depends on runtime SMTP configuration and was not verified by this code-only documentation review.
