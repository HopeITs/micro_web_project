# X17 on Google Stitch: eleven proposed changes (29 December 2026)

Status, 29 December 2026: **decided by the owner. Approved: 1 to 7 and 9 to 11, with the owner's additions to 4 and 6 below. Refused: 8.** **Nothing is built.** The rest of the approved design stays as written in [../README.md](../README.md).

## The owner's answer (in short) and what it changed

- **4:** add selection to every table of the system, with the actions following it (totals, export and so on act on the selected rows), easy and pleasant to use. Drawn: `list-select`, `phone-list-select`.
- **6:** add the last questions the person asked to the ready ones; without added questions the search field has no use, because the number of ready questions is fixed. Drawn in `reports-stitch`. Search covers both.
- **7:** asked whether side windows go away in general. Answer given: no. They stay for a quick look and short entries; "open the full file" leads from there to the page.
- **8:** not understood, and the picture beside it was another screen (add a complaint). Corrected, then **refused**: all fields stay visible in one page as today, and the list of sections at the side also stays, to jump straight to a section. The drawing `form-stitch` is kept as a record only; do not build it.
- "I agree with the other suggestions" was read as including No. 10, although the advice was to leave it. The owner was told so, and answered "agree with everything else".

## Selection, the rules (No. 4)

1. A checkbox starts every row, in every list of the system. On the phone selection starts from «⋮».
2. With one row or more selected, one bar appears above the table: how many, "select all N", the actions, "cancel". It replaces the page's own Excel / report / save buttons, so no button can mean two things.
3. The checkbox in the head selects the rows shown; "select all N" selects the whole filtered list.
4. Totals, Excel, "add to report" and statistics act on the selected rows; the totals of the whole list stay as a small line.
5. Each table adds its own actions, only for who may do them. When an action fits only some of the rows, the button says how many. Undo, permission and state per row, record rules and a log line per change: as approved on 28 December (the ten helpers).
6. The selection stays when the order changes and is cleared when the conditions change.

Rules 1 to 6 are the proposal's reading of the owner's request, told to the owner on the page. Stages: 2 for its lists, then 3 and 6.

## Last questions, the rule (No. 6)

Own questions only, typed or chosen from the ready ones; pressing one runs it again with today's numbers. For the builder: `ai_queries` keeps the typed text after removing names, and the conditions in `spec`; whether that is enough to show and repeat a question was not tested.

## The eleven

- Side by side page: `index.html` here (also a private page: https://claude.ai/artifact/KT5EkGe4h8RnT6Ti7Wcdbp); pictures in `pictures/` (`*-approved.png` from the mockup, `*-stitch.png` the new drawing, `*-select.png` after selecting; the form has no approved picture, the page shows a sketch of today's form instead). Names and numbers are invented.
- Stitch project: https://stitch.withgoogle.com/projects/2393956045638278889 (private; it also holds superseded first versions, the pictures here are the ones that count).
- Reviewed with the skill `ui-ux-pro-max`; colours and rules of the identity from `hc-ui-ux`. Stitch has no Somar Sans, so the drawings use Rubik; the word «الشعار» stands for the logo.

| No. | Change | Kind | Stage | What changes in the built stage 1 | Advice | Picture |
|---|---|---|---|---|---|---|
| 1 | Today: the button names the work («سجّل التسليم», not «افتح الخطوة»); late files in a group of their own on top | ease of use | 1 | button words, a heading above late files | take | `today` |
| 2 | Today: today's agenda activities beside the work asked for | ease of use | 1 | one new card; the figures move under the chart | take | `today` |
| 3 | Follow-up: columns «تنتظر الآن» and «منذ» beside the name; step signs of one size | ease of use | 1 | two columns; days leave the step cell | take, see remark | `follow` |
| 4 | List: conditions panel starts folded, opens from «+ شرط», chosen conditions above the table; one-line rows; zero-count states hidden; currency in the column head | ease of use | 2 | none | take | `list`, `list-select` |
| 5 | Statistics: biggest first, chart and table in the same rows | ease of use | 2 | none | take | `stat` |
| 6 | Reports: saved reports visible, search in the ready questions | ease of use | 4 | none | take | `reports` |
| 7 | Project file as a page: next step first, phases in one line, loan, then details (the next-step card exists today; the order is new) | ease of use | 5 | none | take | `file` |
| 8 | Application form: one section at a time with previous / next, and the names of the missing fields beside the save button. **Corrected:** the mistake beside its field, the fixed save bar, the list of steps, the draft and the missing list all exist today | ease of use | 5 | none | **refused by the owner** | `form` |
| 9 | Phone list: fewer tools above the rows; first project in the upper third, 7 visible instead of 3 | ease of use | 2, 3 | none | take | `phone-list` |
| 10 | Phone Today: buttons as wide as the screen | ease of use | 1 | button shape on the phone | was: leave (longer page); approved | `phone-today` |
| 11 | Charts in neutral greys; state shown by icon and word instead of a coloured dot | look only | 1, 2 | chart colour in Today | take | `today`, `list`, `stat`, `dark` |

## Remarks beside the owner's decisions

- No. 3 brings back the «منذ» column that was removed on 28 December to calm the screen. The owner was told and approved it.
- The skill suggests other palettes and fonts. Not adopted: the identity is fixed.

## Not in the drawings, but stays

The explanation of "funded", the follow-up signs "partial record" and "waiting for confirmation", the choice of what to view («أريد أن أرى», inside the folded panel), amounts in dollars with their sign (No. 4 removes only the repeated Syrian currency), and the remaining ready questions. Which form fields are compulsory is an example in the picture, not checked against the program.

## Checked

Every drawing viewed after correction: Arabic, right to left, menu items. Contrast of 14 small or grey or red text samples measured in five of the ten drawings (today, reports, form, list, dark): lowest 4.7, limit 4.5. The page checked at 375, 760 and 1360 px, light and dark.

Not checked: staff have not tried it; English is not drawn; the drawings are pictures, not working screens.
