<?php
// includes/surgery_tracker.php
// The surgery status tracker (2026-12-08): the SAME component on the
// attending doctor's confinement record, the surgeon's Surgery Schedule and
// the anesthesiologist's My Surgeries / evaluation page.
//
//   Requested -> Scheduled -> Cleared for anesthesia -> Surgery -> Done
//
// Each step shows who / when underneath. Declined, On hold and Cancelled
// replace the step where the surgery stopped, in red, with the reason.
// Steps come from surgery_tracker_steps() (includes/surgery.php); styles in
// assets/css/surgery-workflow.css (.sx-track).

require_once __DIR__ . '/surgery.php';

function render_surgery_tracker(array $surgery, ?array $eval): string
{
    $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $steps = surgery_tracker_steps($surgery, $eval);
    $out = '<ol class="sx-track" aria-label="Surgery status">';
    foreach ($steps as $i => $st) {
        $mark = $st['state'] === 'done' ? '✓' : ($st['state'] === 'bad' ? '!' : (string) ($i + 1));
        $label = $st['state'] === 'done' ? 'done' : ($st['state'] === 'now' ? 'current step' : ($st['state'] === 'bad' ? 'stopped' : 'not yet'));
        $out .= '<li class="sx-tk is-' . $h($st['state']) . '">'
            . '<span class="sx-c" aria-hidden="true">' . $mark . '</span>'
            . '<span class="sx-tk-t"><b>' . $h($st['label']) . '</b><span class="sx-sr"> (' . $label . ')</span>'
            . ($st['sub'] !== '' ? '<small>' . $h($st['sub']) . '</small>' : '')
            . (!empty($st['reason']) ? '<em>' . $h($st['reason']) . '</em>' : '')
            . '</span></li>';
    }
    return $out . '</ol>';
}

/** Small coloured status pill for staff lists. */
function surgery_status_pill(string $status): string
{
    $tone = [
        'requested' => 'gray', 'scheduled' => 'blue', 'cleared' => 'green', 'on_hold' => 'red',
        'declined' => 'red', 'completed' => 'green', 'cancelled' => 'gray',
    ][$status] ?? 'gray';
    return '<span class="sx-pill is-' . $tone . '">' . htmlspecialchars(SURGERY_STATUS_LABELS[$status] ?? ucfirst($status)) . '</span>';
}
