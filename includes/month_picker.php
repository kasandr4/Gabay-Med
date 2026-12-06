<?php
// includes/month_picker.php
// Month picker with the month NAME (2026-12-03).
//
// <input type="month"> is not supported by Firefox (it falls back to a plain
// text box where people see "2026-1" and have to guess the format), so the
// month fields in the date-range filters and reports use this instead: a
// "December" dropdown + a year dropdown. A hidden input with the same name
// still carries "YYYY-MM", so the server side (al_date_range() etc.) is
// untouched.
//
//   al_month_picker($name, $value, $label, $class = 'filter-select', $inputAttrs = '')
//
//   $name        form field name sent to the server (e.g. 'month', 'from_month')
//   $value       current value "YYYY-MM"; empty / invalid -> the current month
//   $label       accessible label, e.g. 'From month'
//   $class       CSS class for the two dropdowns ('' when the page styles bare selects)
//   $inputAttrs  extra attributes for the hidden input, e.g. 'onchange="this.form.submit()"'
//                (the hidden input fires "change" whenever either dropdown changes)

function al_month_picker(string $name, string $value, string $label, string $class = 'filter-select', string $inputAttrs = ''): string
{
    static $assetsDone = false;

    $names = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    $e = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');

    if (!preg_match('/^(\d{4})-(\d{1,2})$/', trim($value), $m) || (int) $m[2] < 1 || (int) $m[2] > 12) {
        $m = [null, date('Y'), date('n')];
    }
    $selYear = (int) $m[1];
    $selMonth = (int) $m[2];

    // Next year (future-dated appointments) back ten years; keep the chosen
    // year in the list even when it falls outside that span.
    $thisYear = (int) date('Y');
    $years = range($thisYear + 1, $thisYear - 10);
    if (!in_array($selYear, $years, true)) {
        $years[] = $selYear;
        rsort($years);
    }

    $cls = $class !== '' ? ' class="' . $e($class) . '"' : '';
    $h = '<span class="al-month-pick" data-month-pick>';
    $h .= '<select' . $cls . ' data-mp="m" aria-label="' . $e($label) . ' - month">';
    foreach ($names as $i => $n) {
        $h .= '<option value="' . sprintf('%02d', $i + 1) . '"' . ($i + 1 === $selMonth ? ' selected' : '') . '>' . $n . '</option>';
    }
    $h .= '</select>';
    $h .= '<select' . $cls . ' data-mp="y" aria-label="' . $e($label) . ' - year">';
    foreach ($years as $y) {
        $h .= '<option value="' . $y . '"' . ($y === $selYear ? ' selected' : '') . '>' . $y . '</option>';
    }
    $h .= '</select>';
    $h .= '<input type="hidden" name="' . $e($name) . '" value="' . sprintf('%04d-%02d', $selYear, $selMonth) . '"'
        . ($inputAttrs !== '' ? ' ' . $inputAttrs : '') . '>';
    $h .= '</span>';

    if (!$assetsDone) {
        $assetsDone = true;
        $h .= '<style>.al-month-pick{display:inline-flex;align-items:center;gap:6px}</style>'
            . '<script>(function(){if(window.__alMonthPick)return;window.__alMonthPick=true;'
            . 'document.addEventListener("change",function(ev){var s=ev.target;'
            . 'if(!s||s.tagName!=="SELECT"||!s.closest)return;var w=s.closest("[data-month-pick]");if(!w)return;'
            . 'var h=w.querySelector("input[type=hidden]");'
            . 'h.value=w.querySelector("[data-mp=y]").value+"-"+w.querySelector("[data-mp=m]").value;'
            . 'h.dispatchEvent(new Event("change",{bubbles:true}));});})();</script>';
    }
    return $h;
}
