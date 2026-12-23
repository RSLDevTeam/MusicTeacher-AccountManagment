# Music Teacher Forum

Launch one public forum at `/forums`. Visitors can search and read published public discussions. Verified accounts can contribute. Use the topic filters to build up activity before introducing dedicated boards.

## Naming and demand

Semrush Keyword Overview, UK and US databases, December 2026. Estimates are monthly searches in each market. A zero estimate can include low-volume terms.

| Query | UK | US |
| --- | ---: | ---: |
| music teacher forum | 20 | 20 |
| music teachers forum | 0 | 0 |
| music teacher community | 0 | 0 |
| piano teacher forum | 20 | 20 |
| guitar teacher forum | 20 | 20 |

The singular name fits the broad audience. The archive has only two automatically classified piano threads and five guitar threads. A dedicated section needs regular participants to keep questions answered. Review new activity monthly. As a starting decision rule, consider splitting out a topic after three consecutive months of at least 20 new discussions per month, 10 distinct contributors per month and most questions receiving a reply within 48 hours. Check that the remaining general forum will still be active and identify a moderator for the new board. These are proposed thresholds.

Keep discussion URLs stable when boards change. The current page and API resolve the music-teacher board explicitly. A second board will need board selection, scoped read and write permissions, topic configuration, board landing pages and a cross-board dashboard query. Keep the current base URL as the general board and use /forums/boards/{slug} for those new sections. Keep search and For You useful across them.

## Archive and release

The local preview contains only WordPress board 2916, Teacher Support & Exam Help. The snapshot has 232 published topics and 1,485 replies. Help Centre, Student Forum, pending content, password-protected content and orphan replies are excluded. The extractor reads phpMyAdmin rows without executing the dump.

Run from the account repository with access to the private export and local application storage.

```sh
umask 077
python3 scripts/extract_forum.py "$HOME/Documents/localhost.sql" 2916
docker compose exec -T app php artisan migrate
docker compose exec -T app php artisan forum:import --local-preview
```

The JSON file stays in storage/app/private. Use a clean target for each review snapshot. Re-running the import skips existing WordPress IDs and preserves their content and status. The preview switch is local only. The normal command creates staged records which are excluded from public queries. Neither command publishes the archive.

Before launch, review text and titles for names, identifying student details, links, obsolete advice, lost formatting, permission to republish and inaccurate topic labels. Names in messages can survive automated contact removal. The display labels for imported authors are placeholders. WordPress IDs stay internal. Unlinked members’ badges show an estimate based on recorded public activity. This display score grants no account XP or permissions. Resolve account links separately before attributing old posts or awarding historical XP. Confirm the old permalink inventory, map redirects to the final thread URLs and check canonical pages. Promote only reviewed records using a separate release migration. Check topic and reply totals again. Never deploy the local preview database.

## Tags and dates

Both entry points open the same composer. Teachers choose one to three tags. Custom tags become discoverable when the discussion is published. Imported titles receive suggested secondary tags using ForumTags. Review the suggestions before release. Counts overlap when a question has several tags.

Use /forums as the public landing page. The old workspace path redirects permanently, preserving queries. Canonical discussion URLs contain a stable numeric ID and a readable slug. Keep exact publication times in structured data. Display “Over a month ago” after 31 days and show last-reply dates only within 30 days.

## Participation

For You prioritises followed topics and categories matching the member’s instruments. Following a discussion leaves its feed position unchanged and enables in-app notifications for new replies. Within each group it uses latest activity. Following combines selected discussions and topics. Saved discussions are private. Readers can link to a specific reply in long threads.

New posts go to the administrator review queue at `/forums?view=review` until the author reaches Trusted Teacher (160 XP). Administrators can post directly. The queue also handles edits from members below the publishing threshold. Authors see their edits immediately while other readers see the last approved version. Deleting a discussion removes all replies. Deleting a comment keeps its follow-ups. Content and attachments are removed while published scoring records remain for earned XP. XP comes from incoming likes, distinct participants per discussion, the asker’s first liked direct answer, a single chosen useful answer and tried ideas. Avoid rewards for post volume. Track time to first reply, unanswered share, returning contributors and searches with no results when deciding which areas to improve.

## Audience and media

Forum discussions are public. Dashboard discussions default to public with an optional dashboard-only audience for signed-in members. Earlier teacher-only posts retain their original access restrictions. Replies inherit the root audience. Administrators can review pending content. Existing WordPress rows default to public audience and retain their independent staging status.

The image endpoint checks publication and audience on each request. Use persistent private Laravel storage shared between serving instances. Each post can include three JPEG, PNG or WebP files up to 2 MB each. Keep upload limits above the multipart request size. Formatting on new posts and replies uses the About toolbar and a server-side allowlist. Historical imports still display their cleaned plain text.

A reaction change updates one existing like record. All seven reactions count equally towards community XP.

## Administrator insights

The teacher menu links administrators to `/rsl-awards/insights`. Both the page and `GET /api/v1/insights/forum` require administrator access. The API returns public aggregates with private, no-store caching. Periods are 7, 30 or 90 UTC calendar days including today, all non-imported activity, or the WordPress archive. Only local development includes preview rows.

- Each root discussion is a question. A reply from a different identifiable contributor counts as an answer. Median wait uses the first such reply per answered question and original submission timestamps, so moderation delays and migration dates can affect it.
- Replies per discussion includes author follow-ups and discussions with zero replies. This and the answer metrics use roots started in the period.
- Daily activity and contributor counts include replies to older threads. Returning means posting on two or more distinct UTC dates within the period. Anonymous authors are excluded from contributor counts. WordPress IDs are counted separately from current accounts.
- New replies to imported threads count towards current posting activity. The archive report counts imported rows only.

## Public forum discovery

Related discussions use shared tags. Unanswered matches use followed tags and teaching instruments. The composer compares draft titles locally against up to 500 recent public titles. Public contributor summaries use linked accounts and public contributions only. No inferred identity is attached to an imported author.

In-forum notifications show up to five undismissed public replies by other members on owned or followed threads and direct responses to a member’s own reply. Mark as read persists per account. Following a discussion can surface previous replies. Notifications refresh with the forum page. They do not send email or push messages.
