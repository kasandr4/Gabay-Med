# GabayMed

Hospital management system (PHP 8.2 + MariaDB on XAMPP) with portals for
admin, head pharmacist, doctor, staff roles, laboratory and patients, plus
the public pages (landing, login, register, legal).

## Design rules

These apply to every portal and the public pages.

### Tokens
- **No raw hex outside the token file.** All colours, shadows and the number
  style live in `assets/css/tokens.css` as `--gm-*` variables. Every
  stylesheet starts with `@import url("tokens.css");`.
- Exceptions that keep raw hex: HTML email bodies (email clients ignore CSS
  variables), SVG image files, print/PDF/Word/Excel sheets (including pop-up
  print windows), and `<meta name="theme-color">`.
- For alpha, use the `-rgb` twin: `rgb(var(--gm-deep-rgb) / .12)`.
- Old per-file variables (`--teal`, `--primary`, `--text-muted`, ...) are
  aliases of tokens; new code uses `--gm-*` directly.

### Colour
- One brand teal everywhere: `--gm-primary` `#0B8FAC`, deep `--gm-deep`
  `#0C3F4B`, ink `--gm-n-900` `#122B33`.
- Every grey is teal-tinted: use the `--gm-n-*` scale, never plain or slate
  greys (`#888`, `#ccc`, `#64748b`, ...).
- Status colours (green / amber / red, with `-50` tints and `-700` text
  shades) are only for status. Categories use `--gm-cat-*` (doctor avatars)
  and `--gm-dept-*` (departments); info uses blue, never status colours.

### Shadows
- Tinted with `#0C3F4B`, never black or blue-grey: `--gm-shadow-sm/md/lg/xl`.
- Coloured buttons get a soft shadow in their own colour:
  `--gm-shadow-primary/green/amber/red/deep`. Disabled buttons have none.

### Text
- Minimum 12px everywhere (sidebar section titles, hints, chips, table meta
  and footers included); print previews are excluded.
- Below 13px, weight 500 or more.
- Text contrast at least 4.5:1. `--gm-n-600` is the lightest grey allowed
  for text; `--gm-text-disabled` (`--gm-n-500`) is only for disabled or
  inactive controls (WCAG-exempt).

### Numbers
- Use `.num` (slashed zero + tabular digits, Inter) on reference and ID
  numbers, OTP inputs, PhilHealth PIN, lot numbers, barcodes, lab result
  values, prices, stock quantities, dates/times in tables and report figures.
  The records engine (`al_cell_html()`) adds it to date, number, id, ref,
  lot, batch and quantity columns automatically.

### Layout and viewport
- `100svh` (with a `100vh` fallback) for the sidebar, overlays, modals and
  full-screen pages; `100dvh` only where content must follow the address bar.
- Nothing scrolls sideways at 360px: wide tables scroll inside their own
  wrapper with a visible fade.
- Button labels never wrap; on phones, button groups stack full width.
- Page titles, filters, cards and tables share one left edge; centre only
  standalone cards (login, success screens, empty states).

### States and motion
- Never remove the focus ring without a visible `:focus-visible` replacement.
- Say urgency in words, not only colour ("Expires in 12 days", "Low stock:
  8 left (min 20)", "Code expires in 4:59").
- One strong primary action per view; secondary actions are ghost or link.
- Fades use multi-stop eased gradients, not two-stop.
- Fade overlapping things as a group (stacked cards, toasts, a dropdown and
  its shadow).
- Animate only `transform` and `opacity`; keep `prefers-reduced-motion`
  working everywhere.
