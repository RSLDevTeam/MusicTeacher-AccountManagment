# Teacher handles

Proposed policy for MusicTeacher.com. A teacher with @eliza-fyfe shares https://musicteacher.com/profile/eliza-fyfe. Changing a handle leaves their display name, RSL Awards sign-in and profile identity unchanged.

## Initial assignment

- Import existing WordPress public slugs first, including unlinked profiles. Preserve legacy handles even when they break the new rules. Resolve conflicts with reserved names, duplicates and unsafe URL paths manually. Let teachers keep a legacy handle when editing other details. Validate any replacement against the new rules.
- Every new teacher needs a handle from account creation. After checking for a migrated profile, automatically assign one from the RSL Awards given and family names. Transliterate to lowercase letters, join with a hyphen and truncate safely. If taken, append a short alphabetic word such as -alto, retrying with other words or letter suffixes within the length limit. If there is no usable name, combine neutral words such as willow-piano. Never use email or SSO identifiers.
- Future onboarding shows the assigned handle with options to keep or customise it. No manual entry is required. Confirming the initial choice before first publication does not consume a change.

## Rules for new choices

- Require 3–30 characters using lowercase a–z and single internal hyphens. Trim spaces, strip one leading @ and lowercase before validation. Reject digits, punctuation, spaces, repeated hyphens and leading or trailing hyphens. Show the final spelling before confirmation.
- Reserve staff, brand and route names including admin, administrator, staff, moderator, support, help, security, billing, official, musicteacher, musicteachercom, rsl, rslawards, rockschool, api, account, login, logout, register, profile, teachers, search, settings and dashboard. Ignore hyphens when matching that list. Review impersonation reports and allow staff to block additional names.

## Try, review and publish

1. Manage handles in Account settings, with separate rows for the handle and public URL. Link the handle below the instruments in Edit profile to the expanded Account settings editor. Show a public profile link alongside it and offer open and copy actions in the student preview toolbar only when the teacher has chosen to show their profile. Provide a fixed @ prefix, short rules, a live profile preview and debounced availability feedback announced to screen readers. Offer alternatives when taken.
2. Allow unlimited draft edits and keep the last few suggestions in the editor for comparison. Drafts reserve nothing and never change a live link. Review change opens a comparison of the current and proposed URLs. Keep editing returns to the draft.
3. Recommend one confirmed public change per rolling 30 days. Show the exact next eligible date before confirmation and throughout the cooldown. Explain that the old handle becomes available to others and existing links may eventually lead to another teacher. Use an explicit “Publish and release old handle” action. No undo. Support can review exceptional safety cases.
4. Release the old handle as soon as publication and cache invalidation succeed. Do not redirect reusable URLs. Return an unavailable page while unclaimed. Once reclaimed, the link belongs to the new teacher. Prompt the former owner to update shared links. Legacy handles that fail current validation cannot be chosen again.

## Delivery sequence

1. Keep the WordPress import slug immutable for repeat imports. Use imported_teacher_profiles.guid or an equivalent stable identity for new teachers. Store unique active handles, reserved names and pending publication claims separately from change history. Historical entries do not block reuse.
2. Authenticate and rate-limit checks and saves. Derive ownership from the session. Lock the profile, recheck the current handle, eligibility and availability, then atomically claim the candidate and queue publication. A competing claim returns a conflict with suggestions. A no-op consumes no allowance.
3. Update musicteacher-website/app/profile/[slug]/page.tsx before enabling changes. Resolve public handles through the ownership table to the stable source record for R2 profiles/{slug}.json and D1 teachers.slug and teacher_media portrait lookups. Never fall back to an old source slug for released handles. Use stable IDs for contact requests, saved teachers and bookings.
4. Update canonical URLs, search results, contact links and sitemaps. Invalidate old and new cache entries before reuse. Version publication jobs to prevent stale retries affecting a new owner. Keep the old handle active until cutover. Start the cooldown only on success. On failure, show pending status and retry or cancel the pending claim safely.
5. Test import reruns, legacy replacements, automatic assignment collisions, reserved variants, simultaneous claims, unlimited previews, cooldown boundaries, the Account settings editor, failed publication, portrait lookup, reassignment, stale links, visibility and deletion.

## Discussion mentions

Members can mention up to two other teachers who have already published in that thread. Starting a discussion has no existing participants. Administrators can also mention teachers outside the thread. Both suggestions and submissions require linked, visible profiles. A plain @name in an archived post carries no identity.

The server stores each original spelling with the teacher profile GUID in the post or pending revision. The reader sees the current handle and teacher card. A hidden or missing target leaves plain text. When handle publication ships, use the active ownership table for lookup and display in place of the current slug. Preserve GUIDs through all renames.

Email is future work. Queue only on approved publication, deduplicate by post and recipient GUID across revisions, and skip recipients who have lost access or opted out. Rate-limit repeat notifications per sender and recipient across discussions. Apply a separate notification review gate if trusted direct publication should not trigger email.
