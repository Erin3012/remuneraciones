# UI design standard

## Page width and margins

- Every application module uses the same full-width `main` content area as the attendance book.
- The page container must not have a narrow `max-width`; use consistent horizontal gutters: `clamp(16px, 3vw, 48px)` on desktop and `12px` on narrow screens.
- Keep cards, tables, summaries, and page headings aligned to those shared gutters so one tab does not look narrower than another.
- Limit the width of an individual form, text block, or document preview only when readability requires it. Do not narrow the overall page container to do so.
- Keep wide tables inside their own horizontally scrollable wrapper instead of shrinking the whole page.
- Preserve explicit print layouts and intentionally narrow public/login panels; those are content-level exceptions, not alternate application page margins.

## Consistency rule for future screens

Before adding a page-specific width rule, check the shared `main` layout first. New modules should inherit the global page width and spacing from `public/style.css`; add a page-specific override only for a documented content need.

## Monthly entry modules

- Use the same workflow as overtime: a compact entry form, period selector and worker search, then a monthly per-worker summary followed by the detailed dated register.
- Keep automatic totals clearly read-only in Variables y cálculos and link to the source module so users know where to enter or correct the information.
- On mobile, stack the entry fields and keep long registers horizontally scrollable; do not render a full list of dates unless the user asks for it.
