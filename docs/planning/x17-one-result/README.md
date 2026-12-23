# X17: one result, one screen (proposal, 23 December 2026)

Status: **proposal, waiting for the owner's approval. Nothing in the product has changed.**

Requested by the owner on 23 December 2026: the team finds "My desk", the reports page, the search and filter pages and the sidebar complicated; the desktop program showed everything simply. Propose screens and a way of working that let each user reach all information and build reports and statistics without a programmer.

## Mockup

`mockup.html` with `mockup.css`, `data.js`, `app.js`. All names and numbers are invented (fixed seed). `node build.mjs <output.html>` writes one self-contained file.

## What was found on the current site

Measured as administrator at 1440×900 on synthetic data: 32 sidebar items; "All requests" shows 77 controls and its first row starts at 556 px.

AI agents acting as staff tried 11 tasks (finance, data entry, manager, monitoring): 3 completed. They are not staff, so the numbers show direction only. Faults worth fixing whatever is decided:

- The global search listed another person's actions first, and Enter opened the wrong file.
- A question in plain words was silently answered with a different question.
- The report element "funding per year" gave wrong or empty output, and this was exported to Word.
- "Funded" gave 90 or 110 on the same data, depending on the screen.
- Going back after opening a number lost the report.

## The idea

1. One screen for all records: "I want to see" (the desktop's "Search By"), a few conditions, "+ another condition", ranges and "all except".
2. The title is a sentence made of the conditions; each part can be changed or removed there.
3. List and statistics are two looks at the same conditions. Every number and every bar opens its own list.
4. "Add to report" collects results in one document.
5. "Today" is a home page by role. The sidebar has six doors: Today, Projects, Families, Money, Follow-up, Reports; plus "New" and settings.
6. One search box shows what it understood, the number of results, and the words it did not understand.

## Checked in the mockup

- Second tester: 10 of 11 tasks completed, one partial (bars of a compared chart opened a wider list). Fixed afterwards; the tester did not repeat the task.
- After the fix, 9,758 chart bars and table numbers were compared with the lists behind them: no difference.
- No sideways page scroll at 375, 768, 1024, 1280, 1366 and 1440 px, no script errors. The project table itself still scrolls about 30 px inside its frame at 1024 and 1280, and more at 768.

## Not checked

- Real staff have not tried it.
- Speed of live counts on the real data.
- Excel, Word, PowerPoint and PDF are only simulated; data entry screens are not redesigned; English is not in the mockup.
- 5 of the record types are in the mockup; the others appear as names only.

## Decisions needed from the owner

1. Column filters open from the column name, in place of the always visible row (changes the list standard of 4 December 2026).
2. One meaning of "funded" everywhere: every project that received a loan, running or finished, counted by funding year.
3. The six doors of the sidebar and their names.

## Stages, if approved

1. Sidebar and "Today".
2. List and statistics screen for projects and money, beside the current screens until accepted.
3. Other record types and the single search box.
4. Report document; then removal of the old screens after the owner's approval.

To keep in mind when building: the conditions belong in the page address so that a result can be shared and "back" works; permissions, city scope and exports stay on the existing data engine. No new tables are expected so far; any schema change needs its own approval.
