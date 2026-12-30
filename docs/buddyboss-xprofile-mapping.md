# BuddyBoss xProfile migration worksheet

Draft for review · 24 December 2026 · MusicTeacher.com

**82 supplied fields** · 71 mapping candidates (including unresolved fields) · 11 explicit exclusions

Scope covers the supplied xProfile list. This document records proposed mappings and existing behaviour. No import has run. The source list has been checked against repository code and handover notes, without inspecting live member data or a complete BuddyBoss field export.

## What we know

The current Laravel profile importer takes only WordPress user ID, email and slug. The profile editor accepts many more fields in a listing draft. The website separately reads BuddyBoss snapshots, builds a search index and stores certification records. A field can already be visible on the website without having an editable destination in Laravel.

Use the numeric part of each `field_` key below. **Editor** indicates a matching draft field. **Website** indicates an existing website consumer but no matching editor control identified. **Private** indicates an account, administrative or historical value. **Enhancement** marks a planned editable field. **Decide** indicates a proposed mapping requiring confirmation. **Exclude** follows the supplied instructions. A destination here does not authorise publication.

## Identity and account matching

| ID | Source | Status | Destination and handling |
|---|---|---|---|
| 2092 | profile.musicteacher.com GUID | Private | Retain verbatim in admin user information only. Allow missing, invalid or duplicate values. Never use for matching, ownership, routing or storage. |
| 1 | First Name | Private | Candidate local `first_name` and source for certificate first name. Preserve existing local edits. |
| 2 | Last Name | Private | Candidate local `last_name` and certificate surname. Keep the separate certificate display name. |
| 3 | Username | Private | Legacy username. Public profile code prefers root `user_login`. Keep for comparison only unless a specific use is confirmed. Never assume this is the profile handle. |
| 936 | Community Username | Private | Separate commission account credential. Confirm eligible accounts. The admin tool already reads the snapshot and supports encrypted local credentials. |
| 937 | Community Password | Decide | Keep out of the general import, drafts, logs and example files. Confirm whether the existing commission-only lookup is sufficient or a separate credential transfer is required. Never use for RSL sign-in. |
| 1856 | Terms and Conditions | Private | Preserve the original response if present. Expect version history only. Leave acceptance time unknown. Future confirmation is a separate process. |
| 1869 | Membership Terms Version | Private | Preserve the original version string. Never substitute registration or import time for acceptance. |
| 1870 | Terms of Service Version | Private | Preserve independently of membership terms. A version alone does not establish acceptance. |

**WordPress account data outside xProfile.** Import `ID` as the source user ID, `user_email` for reconciliation and `user_registered` as the original registration date, separate from Laravel creation and import times. Initialise every imported account as **Music Teacher** regardless of WordPress roles or BuddyBoss type. Grant no additional privileges from those roles. Preserve subsequent account changes on reruns.

**Laravel Profile GUID.** Every user needs a unique, stable Laravel-generated profile GUID, including community members, schools, admins and users without listings. Laravel currently assigns `imported_teacher_profiles.guid` to imported listings. Verify ownership before adopting an existing Laravel GUID for the corresponding user. Generate a fresh one wherever missing. Keep it across retries, handle changes and profile type changes.

**Reconciliation.** Maintain a private mapping from source site and WordPress user ID to Laravel user and Profile GUID. Hold ambiguous matches for review. Never merge on email, username or name alone. Preserve live slugs from the existing profile URL under the [handle policy](teacher-handles.md). Flag conflicts without using 2105. Keep historical terms separate from current `terms_accepted` and `pilot_acknowledgement`.

## Teaching profile and visibility

| ID | Source | Status | Destination and handling |
|---|---|---|---|
| 5 | About | Editor | `bio`. Preserve supported formatting after sanitising. Use plain text for search only. Flag over 10,000 characters. |
| 6 | Location | Editor | `location` for in-person lessons, up to 255 characters. Respect existing address visibility. Treat “Online” as a format, not an address. |
| 7 | Geolocation | Editor | Split latitude,longitude into `latitude` and `longitude`. Validate ranges and flag missing, malformed or sentinel 0,0 values. Do not invent a venue. |
| 8 | Instrument(s) Taught | Editor | Ordered unique `instruments`. Map approved names before forming the editor’s comma-separated list. Preserve unknown choices for review. |
| 74 | Primary Instrument | Editor | `primary_instrument`. Check membership in 8. Editor allows “Multiple Instruments” for multiple selections. Website search may fall back to the first original instrument. Flag conflicts instead of silently reordering. |
| 67 | Where do lessons take place? | Editor | `formats` list. Teacher’s location → `teacher_venue`, student’s house → `student_home`, online → `online`. Retain combinations. Check the actual option labels. |
| 71 | Fully Booked Up? | Editor | “Show Profile” → `show`, “Hide Profile” → `hide`. Preserve explicit legacy choices. Flag blank, unknown and conflicting records before publishing. New onboarding defaults to show. Approval and presence in public search remain separate. |
| 301 | Level(s) Taught | Editor | `levels_taught` list. Match beginner through Grade 5, intermediate Grades 5–8, advanced Grade 8 and above, professional musicians/teachers. Check abbreviated and older labels. |
| 310 | Youngest Age Taught | Editor | `youngest_age` integer 1–21. Confirm how “adults only”, age bands and 21+ are encoded. Leave unanswered distinct from an age. |
| 325 | Class Sizes | Editor | `class_sizes` list. Individual, duo, trio and group of four or more. |
| 334 | Graded Exam Preparation | Editor | `exam_boards` list. Retain the explicit no-grades choice separately from blank. Flag conflicting answers. Unknown boards go to private review using `exam_board_suggestion` where possible. Preserve multiple unknowns for review without publishing them. |
| 381 | Genres Taught | Website | Preserve the parent genre list. Website search combines it with 404. |
| 404 | Sub-Genres Taught | Website | Preserve separately and retain parent relationships when provided. Avoid flattening the source into search tags only. |
| 687 | Language(s) Spoken | Editable checkboxes | Import all selected lesson languages for profile display and search. See the editable checkbox options below. |
| 345 | Professional Affiliations | Website | Preserve organisation names as a list. Membership claims do not establish verification. |
| 361 | Affiliate Music School / Institution | Private | Archive the single dropdown selection. No profile display, editing or school account link. |
| 311 | Examinable Discipline(s) Taught | Private | Archive all checkbox selections as a list. No profile display or editing. Keep separate from qualifications held and exam boards. |
| 380 | Performance Opportunities, Performance Coaching & Accompaniment Services | Enhancement | Import as one optional free-text field in the second group of profile enhancements. |
| 607 | Musical inspiration | Enhancement | Import the response about music, artists, bands or composers that inspired the user as a second independent free-text field in the same group. |
| 760 | Supporting Students with SEN / Additional Access Requirements | Editable checkboxes | Import all selected support requirements. Each selection drives a frontend directory filter. |

**Second group of profile enhancements.** Teachers and schools can edit 380 and 607 in the planned editor. Use the biography editor’s formatting, sanitisation and admin review process for each. Show admins the proposed text and retain the last approved version publicly until approval. These are optional additions outside onboarding.

## Pricing and booking

| ID | Source | Status | Destination and handling |
|---|---|---|---|
| 1481 | Preferred Payment Currency | Editor | `currency`. Extract the supported three-letter code, such as GBP. Resolve missing or ambiguous currency before converting prices. |
| 195 | 15 minutes | Editor | `prices` entry with `minutes=15` and `amount_minor`. |
| 196 | 30 minutes | Editor | `prices` entry with `minutes=30` and `amount_minor`. |
| 197 | 45 minutes | Editor | `prices` entry with `minutes=45` and `amount_minor`. |
| 198 | 60 minutes | Editor | `prices` entry with `minutes=60` and `amount_minor`. |
| 1848 | 90 minutes | Editor | `prices` entry with `minutes=90` and `amount_minor`. |
| 258 | Other Lesson Prices | Private | Archive the original free text. Omit from public profiles and teacher or school editing. Do not convert to structured prices. |
| 297 | Discounted Introductory Lesson (free or discounted first lesson) | Private | Archive the Yes/No radio selection. The form defaults to No. Preserve missing answers separately. No profile display or editing. |
| 259 | Lessons Frequency | Editor | `lesson_frequency` list. Daily, weekly, fortnightly, monthly or flexible. |
| 265 | Payment Plans | Editor | `payment_plans` list. Pay as you go, blocks, fortnightly, monthly, termly, vouchers. |
| 271 | Payment Methods | Editor | `payment_methods` list. Match existing options and review spelling variants such as cheque/check. |
| 296 | Cancelation & Rescheduling Policy | Editor | `cancellation_policy`. Accept both legacy spellings and HTML entities. Preserve safe formatting within 10,000 characters. |

For each standard duration, use its own price and the currency’s decimal precision. £12.50 becomes 1250 GBP minor units and ¥3000 becomes 3000 JPY minor units. Omit empty durations. Flag zero, ranges, “from”, contradictory currency symbols and unparseable values. Do not derive five prices from the search index’s cheapest price.

## Website and social links

These are proposed separate links, pending a decision on public display. Validate destinations, retain platform identity, and flag bare handles or HTML containing multiple URLs. The existing public page reads the website and first five social networks for structured data. The editor has no matching link controls identified.

| ID | Source | Status | Proposed handling |
|---|---|---|---|
| 1479 | Website | Website | Extract the intended public website URL from raw text or a link. |
| 1640 | Facebook | Website | Facebook page or profile URL. |
| 1641 | X (Twitter) | Website | X or Twitter profile URL. Keep both domain variants recognisable. |
| 1642 | YouTube | Website | Channel or creator URL. |
| 1643 | Instagram | Website | Instagram profile URL. |
| 1644 | LinkedIn | Website | LinkedIn profile or organisation URL. |
| 1645 | TikTok | Decide | TikTok profile URL. |
| 1646 | SoundCloud | Decide | SoundCloud artist URL. |
| 1647 | Spotify | Decide | Confirm whether artist, playlist, track or other links are allowed. |
| 1648 | Bandcamp | Decide | Bandcamp artist or release URL. |

## Verification, certification and RSL Awards

Keep these outside the editable teacher biography. Preserve human-readable dates 6027 and 6028 alongside their machine-readable equivalents 6055 and 6056 respectively. Compare with existing certification history before creating records. A snapshot represents the current values and may omit earlier awards or revocations.

| ID | Source | Status | Destination and handling |
|---|---|---|---|
| 4987 | Moderation: Safeguarding Status Review | Private | Import the exact review status, including symbols. |
| 4991 | Moderation: Insurance Status Review | Private | Import the exact review status, including symbols. |
| 6275 | Safeguarding Checked | Private | Import verbatim, independently of 4987. Radio choices TRUE and FALSE, default FALSE. |
| 6280 | Insurance Checked | Private | Import verbatim, independently of 4991. Radio choices TRUE and FALSE, default FALSE. |
| 4972 | isCertified | Website | Certification source flag. Check expiry and revocation separately. |
| 6024 | nameOnCertificate | Website | Exact printed name, independent of later account name edits. |
| 5162 | membershipPlan | Website | Preserve plan string separately from membership type and permissions. |
| 6031 | qualificationTitle | Website | Title on this certificate. Separate from the teacher’s general qualifications. |
| 6025 | membershipType | Website | Preserve membership classification. Do not use as platform account type. |
| 6026 | recognition | Website | Preserve recognition wording as supplied. |
| 6027 | dateIssued | Website | `dateIssuedRaw`, original issue date text. |
| 6028 | validUntilDate | Website | `validUntilDateRaw`, original validity text. |
| 5159 | certificationType | Website | Preserve certificate category, distinct from membership and qualification. |
| 6029 | bandOfAttainment | Website | Preserve attainment band as supplied. |
| 6055 | certificationDate | Website | Validated YYYY-MM-DD certification date. Compare with 6027. |
| 6056 | certificationExpiry | Website | Validated YYYY-MM-DD expiry. Compare with 6028. Flag missing or conflicting dates. |
| 5011 | isMigratedRslAwardsTeacher | Website | Preserve original migration flag separately. Current search combines it with 5197 using OR. |
| 5197 | teachesRslAwards | Website | Retain both flags. Mark as teaching RSL Awards if either 5011 or 5197 is explicitly true. A false in one cannot override a true in the other. |
| 6059 | Certificate Download Link | Private | Existing `certificateDownloadUrl`. Confirm link longevity and access rules. Keep private or signed links out of public fields and logs. |
| 6349 | isRockschoolAssociate | Private | Archive the radio value (true/false, default false). No badge or other behaviour. All current Associates are certified, but keep 4972 independent for future changes. |

**Historical checks.** Both review forms show ❌ Not Submitted (default), ✅ Completed, ⏳ Under Review and ⚠️ Action Required. Safeguarding also shows 🌍 Not Required in Your Country. Preserve unknown values, original spelling, symbols and blanks. Do not apply form defaults to missing data or derive checked flags from review states. Defer new verification rules and badges.

The current sync treats a certified record without a normalised expiry as active. Confirm whether that should apply to migrated records. Retain any revocation history. Do not create verified badges from ambiguous flags, review notes or self-reported affiliations.

## Explicit exclusions

Omit these IDs from the new import, including any catch-all copy of the source payload.

| ID | Source | Handling |
|---|---|---|
| 2105 | User nicename | Exclude |
| 935 | Disclaimer and Feedback | Exclude |
| 5046 | Select Professional Development Interests | Exclude |
| 783 | Media | Exclude. Portrait, cover and gallery assets are covered by the separate media plan below. |
| 1649 | External Links | Exclude. Individually named links above remain separate candidates. |
| 3639 | Year of Birth | Exclude |
| 3622 | External music teaching job email updates | Exclude |
| 6066 | canPostInForumWithoutModeration | Exclude |
| 6245 | currentCoursesCompleted | Exclude |
| 6246 | coursesAtLastCertification | Exclude |
| 6914 | fullyBookedUpEmailSent | Exclude |

## Qualifications and years awarded

The website’s `pickQualifications` in `app/profile/[slug]/page.tsx` reads the **Qualifications** group by name. It collects **Qualification** and **Year** separately, sorts each by numeric field ID, filters missing value objects and pairs by position. It prefers raw text, falls back to rendered text stripped of HTML and decodes entities. A title can appear without a year. The page skips entries without titles. There are no fixed field IDs in this reader. The search projection uses source order and flattened text, so use the original group for migration.

Preserve each title and optional year together with their source IDs and order. Prefer explicit repeat identifiers where available. Otherwise verify pairs against the field definitions before removing empty slots. If qualification A has no year and B has 2019, only B should receive 2019. Flag orphan years and ambiguous pairs for review. Keep these entries independent of certificate title 6031 and disciplines taught 311. The additional IDs are outside the supplied 82.

## Separate Cloudflare R2 media plan

1. Inventory WordPress-ID media under `teachers/{teacherUserId}/{kind}/{hash}.{ext}`, including historical variants. The website sync tracks avatars and covers. Locate galleries and confirm ownership separately. Inventory D1 media references, delivery URLs, caches and slug snapshots at `profiles/{slug}.json`. Excluding field 783 does not exclude the files.
2. Resolve each owner through the verified WordPress ID to Laravel Profile GUID mapping. Record source key, destination key, size, checksum and references in a private manifest. Hold unmatched or conflicting files. Laravel photo storage already uses `teacher-profiles/{guid}`. Proposed R2 layout is `teacher-profiles/{Laravel Profile GUID}/{kind}/{hash}.{ext}`. Check for collisions and confirm the destination bucket before copying.
3. Copy first. Verify counts, checksums, content types, access settings and image delivery. Update upload, sync and cleanup paths, D1 references and snapshot URLs together. Reconcile changes made during copying, refresh caches and test public and hidden profiles. Keep the original keys and reference map for rollback.
4. After validation and the rollback period, remove only superseded WordPress-ID objects in the verified manifest. Check for remaining references first. Never run the teacher deletion endpoint for media cleanup. It also removes teacher data and can revoke certifications. Leave unrelated files and slug snapshots intact.

## Editable checkbox options

Import each field as its own list. Teachers can select multiple options and edit them independently. Preserve the labels below, including punctuation. Use the source selection boundaries so that commas and slashes within a label never split a choice. Retain unknown values for review and keep unanswered fields distinct from explicit answers.

### 760 · Supporting Students with SEN / Additional Access Requirements

Are you able to teach students who are / have the following support requirements?

- Blind or Partially Sighted
- Deaf or Hard of Hearing
- Multi-Sensory Needs
- Wheelchair Access Requirements
- Limb Loss / Difference Related Access Requirements
- Autistic Spectrum / Neurodiverse
- Speech, Language or Communication Needs
- Moderate Learning Needs
- Severe Learning Needs
- Profound & Multiple Learning Needs
- Social, Emotional or Mental Health Related Requirements

Each of the 11 options must be independently searchable in the frontend directory. Index each selected option on eligible public profiles. An unanswered field makes no claim about support. These selections describe what the teacher says they can support and imply no formal qualification.

**Filter check.** A teacher who selects both “Blind or Partially Sighted” and “Speech, Language or Communication Needs” should appear under each individual filter. After the second choice is removed and the update is published, only the first should still match. The current website search projection includes languages but has no corresponding 760 entry.

### 687 · Language(s) Spoken

Select the language(s) in which you are comfortable conducting your music lessons. Missing languages and other missing profile options can be requested through a new Help and Support ticket from the editor.

- Afrikaans
- Arabic
- Armenian
- Assamese
- Azerbaijani
- Bengali
- Bodo
- Bosnian
- British Sign Language
- Bulgarian
- Croatian
- Czech
- Danish
- Dutch
- English
- Filipino (Tagalog)
- Finnish
- French
- Garo
- German
- Greek
- Gujarati
- Hakka Chinese
- Hebrew
- Hindi
- Hokkien / Minnan (Taiwanese Hokkien)
- Hungarian
- Indonesian
- Italian
- Japanese
- Javanese
- Kannada
- Khasi
- Konkani
- Korean
- Latvian
- Lithuanian
- Macedonian
- Malay
- Malayalam
- Mandarin Chinese
- Marathi
- Mizo
- Mongolian
- Nepali
- Nguni
- Norwegian
- Odia
- Persian (Farsi)
- Polish
- Portuguese
- Punjabi
- Rajasthani
- Romanian
- Russian
- Serbian
- Sinhala
- Slovak
- Sotho
- Spanish
- Swahili
- Swedish
- Tamil
- Telugu
- Teochew (Chaozhou) Chinese
- Thai
- Turkish
- Ukrainian
- Urdu
- Vietnamese
- Welsh
- Wu Chinese
- Yue Chinese (Cantonese)
- Zulu

Keep all 74 options distinct for profile display and search. For example, a teacher selecting English and British Sign Language should retain both after import, editing and reindexing.

## Archived option labels

Preserve unexpected historical selections too. These lists describe the source controls.

### 361 · Affiliate Music School / Institution

- BIMM Institute
- Bishopbriggs School Of Music
- Blackpool Music School
- Cherry Pie Music
- Derosa Music
- Drumstars
- Jennifer Grace Music & Vocal Academy
- Kingfisher Music Ltd
- Leap Lessons
- Learn Music
- Montgomery Arts Academy
- Natural Notes Music Coaching
- Prestige Music Academy
- Rock On Music Academy
- Shropshire Music Service
- Stonehammer Music
- Sutton Music Academy
- The Institute of Contemporary Music Performance
- The Music Works

### 311 · Examinable Discipline(s) Taught

- L4 Professional Diploma in Performance
- L4 Professional Diploma in Creative Enterprise
- L4 Professional Diploma in Teaching
- L6 Professional Diploma in Performance
- L6 Professional Diploma in Creative Enterprise
- L6 Professional Diploma in Teaching
- Musical Theatre
- Acting
- Screen Acting
- Jazz Dance
- Street Dance
- Public Speaking

The screenshot also shows “L3 Certificate in Supporting Music…” with the ending clipped. Confirm the full label from field definitions.

## Outstanding checks before implementation

- Obtain the field definitions and a redacted Qualifications group with at least two entries, ideally including a missing year. Check repeat keys, field IDs and omitted values.
- Decide which remaining website-only values and social links should be editable or public.
- Confirm whether the existing commission credential lookup suffices and how to handle missing certification expiry and certificate access. Use fictional examples only. Omit passwords and private links.
- Compare counts, blanks, unknown options, duplicates and exclusions by ID. Test reruns with hidden profiles, local edits, conflicting dates and accounts without listings. Verify that each user keeps one stable GUID and each file has the correct owner.

## Evidence reviewed

- Account repository: [media storage](../app/Services/TeacherProfileMedia.php), [reference importer](../app/Console/Commands/ImportTeacherProfiles.php), [photo importer](../app/Console/Commands/ImportTeacherPhotos.php), [profile validation and onboarding](../app/Http/Controllers/TeacherProfilePilotController.php), [admin credential handling](../app/Http/Controllers/AdminUsersController.php).
- Website repository: `lib/teacherMediaSync.ts`, `app/api/sync/teacher/route.ts`, `lib/teacherSearchProjection.mjs`, `app/profile/[slug]/page.tsx`, `app/rsl-awards/users/community.ts`, `app/rsl-awards/edit-my-profile/profileSections.ts`.
- Website handover: `docs/handover/06-teacher-sync.md`, `23-database-column-reference.md`, `25-wordpress-profile-and-moderation.md` and `27-uncanny-recipe-19369.md`.
