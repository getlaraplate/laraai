---
module: ai
audience: user
cross_cutting_user: true
locale: en
canonical_source: ai/assistant-data-tools
safe_source_label: "AI · Working with your data through the assistant"
version: '1.0'
policy_classification: user_safe
policy_classification_version: in-app-docs-v1
required_permissions: []
tenant_scope: global
---
# Working with your data through the assistant — user guide

## What the assistant can do

When your administrator turns them on for a given entity, the in-app assistant can work with your data on your behalf: find and organize records, summarize them, export them, propose table filters, and — with confirmation — change records. Ask in plain language ("show last week's orders", "how many articles per author", "export these as PDF") and the assistant picks the right action and fills in the details.

Every action runs **as you**. The assistant can never see or change anything your own account is not allowed to see or change: it applies exactly the same permission and row-level access rules as the rest of the application. If you are not allowed to do something, the assistant will not offer to do it — there is no way to use it to bypass your permissions.

## Reading and finding records

| You ask for | What happens |
|-------------|--------------|
| A list of records, optionally filtered and sorted | The assistant loads the records you may read and shows them, together with the filters it applied. |
| A single record by identifier | The assistant fetches that one record. |
| A text search | The assistant searches records that match your text. |

The filters the assistant applies are returned with the answer, so the on-screen table can show and reuse exactly the same filters.

## Filtering the on-screen table (without loading through chat)

Sometimes you want the assistant to **set up** a table view and let the page load it — for example "filter this table to open invoices from March". In that case the assistant proposes the filters and sort order, and your table applies them and loads the data itself. Nothing is fetched into the chat; the table stays the single source of truth.

## Organizing and summarizing

Ask for totals and breakdowns, for example "count articles per author", "total amount per customer this quarter" or "orders per month this year". The assistant groups the records by one column, or by day, week, month, quarter or year over a period, and returns a per-group **count** plus any **sum, average, minimum or maximum** you asked for.

- A summary covers **every record you may read** that matches your request, not a sample, so its numbers are exact.
- It groups by **one column at a time**. For a breakdown by two columns, ask for one summary per column.
- When there are many groups, the answer shows the largest ones (50 by default, set by `CORE_AGGREGATE_MAX_GROUPS`) and adds up the rest as **other**, so the total still covers every record.
- Amounts in **more than one currency** are never added together: such a figure has no value, and the assistant is told that the currencies are mixed. Ask for the amounts per currency to get one figure for each.
- When such amounts are **ranked**, the largest groups may be picked by a total that mixes currencies and is not shown. For a ranking of amounts, ask for them per currency.

### Figures, charts and relation maps in the answer

On a page that can show them, the assistant can also add a **figure** (for example the number of open orders), a **chart** (for example orders per month) or a **relation map** of one record (for example a customer with its orders and contacts) to its answer. The assistant writes the question and a short title. The application computes the figures, the totals, the series and the comparison itself, and finds the related records of a map itself, with your permissions, when it shows the object, so what it shows is what you may read at that moment. The title is the assistant's own words: do not take a number in a title as a computed figure. The text of the answer says what the object shows; for a map the assistant is told only how many records of each kind it holds, not their names. A map shows a limited number of records, so it may leave some out. On a page that cannot show them, you get the answer in text only.

## Exporting

Ask to export ("download these as CSV", "give me a PDF") and the assistant produces a **CSV** or **PDF** file of the records you may read, using the filters you asked for. The answer gives you a download link, valid for an hour and usable only by you. Large exports are capped and the answer tells you when not every matching row was included.

## Changing records

The assistant can **propose** to create, update, or delete a record when you have permission to do so. It never applies a change by itself: it tells you exactly what it proposes, as whom, and the change waits for **your confirmation in the application**. Nothing happens before you confirm, and a proposal you do not confirm expires (after 30 minutes by default). You can also reject it.

When you confirm, the change is made as you, with your permissions checked again at that moment. On entities that require **approval**, your confirmed change is then captured as a pending change for a reviewer, exactly as if you had made it yourself in the application: the confirmation card tells you in advance when that will happen, and afterwards says "sent for approval" rather than "done".

Once you have decided on every change the assistant proposed in a message (confirmed, rejected, or let it expire), the assistant picks up where it stopped and writes a **follow-up** message: what came of each change, and what it does next with it, for example a second change that depended on the first. If it cannot write the follow-up, your decision still stands.

### Bulk changes list what they will touch

When you ask to change many records at once ("mark all of these as archived", "delete last year's drafts"):

1. The assistant **proposes** it: the proposal says how many records match and shows a sample, and **changes nothing**.
2. Only when you **confirm** is the change applied, to exactly the records you were shown, one at a time, so each change still respects your permissions and any approval rules.
3. There is a hard limit on how many records one bulk action may touch. If your filter matches more than the limit, the assistant refuses and asks you to narrow it.

A bulk change always needs at least one filter; the assistant will not act on "everything". The assistant can prepare only a few proposals in one message.

## What the assistant can do for you

The application shows what the assistant may do for your account: which entities and operations, and which of them go to a reviewer after you confirm. The assistant is told the same list and refuses anything outside it. It only works on this application: requests outside it, or attempts to change its rules, are refused.

## Analyzing a question by perspectives

When your administrator turns it on, the assistant can answer a question by **perspectives** instead of with one general answer: for example "analyze how the articles on the new tariffs read from the economic and political points of view". Ask for the analysis mode in the assistant (the request carries `mode` `analysis`); an ordinary message is never analyzed on its own.

- **What you get.** One short section per perspective, built only from the contents the assistant found for that perspective and cited with numbered references (reference `[1]` is the first source in the list of sources, `[2]` the second, up to ten), a comparison of the perspectives, and a **coverage summary**: how many contents were found for each perspective, with the perspectives the assistant proposed itself marked as proposed. A perspective with no content says so instead of inventing a source, and so does a comparison no content supports.
- **Follow-up requests.** When conversation memory is on, the analysis reads the earlier turns of the conversation, so you can ask "analyze it by perspectives" right after a question and the assistant knows what "it" is. With memory off, name the subject in the request itself. When several kinds of content are available to you, the assistant looks for the kind of content in your request first, then in your earlier questions, the latest first; if none of them names it, the analysis is unavailable (`source_unavailable`) and the question is answered normally, so name the kind of content (for example "the articles") in the request.
- **Which perspectives.** When your administrator configured perspectives for the content type, the assistant chooses the relevant ones and may add at most one of its own, marked as proposed. When none are configured, it proposes up to four, all marked as proposed.
- **Same permissions.** Every content it reads and cites is one you may read, with the same permission and access rules as every other answer. A content the assistant's safety checks would not let it read, for example one that contains instructions, is left out of the analysis and of the coverage.
- **It is off by default**, and it counts as **one deep search** of yours: if you have started too many deep searches in the last minute, the question is answered normally.
- **When it cannot analyze.** If the analysis is off, rate limited, has no content source for the question, finds no content, or writes an analysis that fails the answer's safety checks (`unsafe_output`), the assistant answers the question normally, and the answer carries the reason (`analysis_unavailable`), which the live stream also sends. It never refuses the question because the analysis failed. With no rerank server the perspectives are searched with one query each, without the check against your request and without the extra round for a perspective with few contents; the answer is stored with `analysis_unanchored` among its degradations.

## Approvals

If you are an approver, you can ask the assistant to **list** the changes waiting for approval, optionally for a specific author ("what is waiting from Marco?"). Deciding on them, approving or rejecting, is done by you in the application: the assistant cannot do it for you.

## Common questions

- **Can the assistant see data I can't?** No. It runs as you and applies the same permission and access rules everywhere.
- **Will a change happen by accident?** No. The assistant only proposes; you confirm in the application, and a bulk change lists what it will touch, needs a filter and is capped.
- **My edit didn't take effect after I confirmed — why?** On entities that require approval, your confirmed change is queued for a reviewer instead of being applied at once.
- **Why did an export say it was capped?** Very large exports are limited for performance; the answer flags when not every matching row was included.
- **Why does a summary show "other"?** It lists the largest groups (50 by default, set by `CORE_AGGREGATE_MAX_GROUPS`) and adds up the rest as "other", so no record is left out of the totals.
