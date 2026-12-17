<?php
// includes/analytics.php
// PostHog for testing (2026-12-15): JavaScript errors, page speed (web vitals),
// clicks and MASKED session replays, so UI changes can be checked in PostHog.
//
// OFF unless .env has POSTHOG_KEY (the public project token, phc_...).
// Leave it empty on any copy that holds real patient data until the Privacy
// Notice mentions it.
//
// Privacy (GabayMed shows patient records):
//   * every typed value is masked in replays (maskAllInputs);
//   * portals: ALL text is masked too, and images / camera / canvas are
//     blocked (ID photos, patient photos), autocapture sends no element text;
//   * public pages: only user-chosen images (blob:/data: previews of an ID
//     or selfie) are blocked;
//   * the query string and #hash are removed from every URL sent, so no
//     patient id, reference number or search text leaves the browser;
//   * visitors stay anonymous: nobody is identify()-ed; only the portal and
//     the role ("doctor", "admin"...) are attached to events.
//
// Hooked in once per page type: includes/portal_sidebar.php (all portals),
// includes/public_footer.php (pages with the public footer), and directly in
// register-verify.php, reset-password.php, patient/lookup-visit.php.

require_once __DIR__ . '/../config/env.php';

if (!function_exists('render_analytics')) {
    /**
     * @param string $area 'public' or 'portal'
     * @param string $portal portal family for portals ('portal' / 'patient'), '' for public
     */
    function render_analytics(string $area = 'public', string $portal = ''): void
    {
        static $done = false;
        $key = trim((string) getenv('POSTHOG_KEY'));
        if ($done || $key === '' || !preg_match('/^phc_[A-Za-z0-9]+$/', $key)) {
            return;
        }
        $done = true;
        $host = rtrim(trim((string) (getenv('POSTHOG_HOST') ?: 'https://us.i.posthog.com')), '/');
        if (!preg_match('#^https://[a-z0-9.-]+$#i', $host)) {
            return;
        }
        $isPortal = $area === 'portal';
        $role = '';
        if ($isPortal && session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['role'])) {
            $role = preg_replace('/[^a-z_]/', '', strtolower((string) $_SESSION['role']));
        }
        $cfg = [
            'api_host' => $host,
            'defaults' => '2025-05-24',
            'person_profiles' => 'identified_only',
            'capture_pageview' => true,
            'capture_pageleave' => true,
            'capture_exceptions' => true,
            'capture_performance' => ['network_timing' => true, 'web_vitals' => true],
            'mask_personal_data_properties' => true,
            'mask_all_text' => $isPortal,
            'mask_all_element_attributes' => $isPortal,
            'session_recording' => [
                'maskAllInputs' => true,
                'maskTextSelector' => $isPortal ? '*' : null,
                'blockSelector' => $isPortal
                    ? 'img, video, canvas, [data-ph-block]'
                    : 'video, canvas, img[src^="blob:"], img[src^="data:"], [data-ph-block]',
                'recordHeaders' => false,
                'recordBody' => false,
            ],
        ];
        $props = ['gm_area' => $area];
        if ($portal !== '') { $props['gm_portal'] = $portal; }
        if ($role !== '') { $props['gm_role'] = $role; }
        $json = fn($v) => json_encode($v, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>
<!-- PostHog (testing): see includes/analytics.php for what is masked -->
<script>
!function(t,e){var o,n,p,r;e.__SV||(window.posthog&&window.posthog.__loaded)||(window.posthog=e,e._i=[],e.init=function(i,s,a){function g(t,e){var o=e.split(".");2==o.length&&(t=t[o[0]],e=o[1]),t[e]=function(){t.push([e].concat(Array.prototype.slice.call(arguments,0)))}}(p=t.createElement("script")).type="text/javascript",p.crossOrigin="anonymous",p.async=!0,p.src=s.api_host.replace(".i.posthog.com","-assets.i.posthog.com")+"/static/array.js",(r=t.getElementsByTagName("script")[0]).parentNode.insertBefore(p,r);var u=e;for(void 0!==a?u=e[a]=[]:a="posthog",u.people=u.people||[],u.toString=function(t){var e="posthog";return"posthog"!==a&&(e+="."+a),t||(e+=" (stub)"),e},u.people.toString=function(){return u.toString(1)+".people (stub)"},o="init capture register register_once register_for_session unregister unregister_for_session getFeatureFlag getFeatureFlagPayload isFeatureEnabled reloadFeatureFlags updateEarlyAccessFeatureEnrollment getEarlyAccessFeatures on onFeatureFlags onSurveysLoaded onSessionId getSurveys getActiveMatchingSurveys renderSurvey canRenderSurvey canRenderSurveyAsync identify setPersonProperties group resetGroups setPersonPropertiesForFlags resetPersonPropertiesForFlags setGroupPropertiesForFlags resetGroupPropertiesForFlags reset get_distinct_id getGroups get_session_id get_session_replay_url alias set_config startSessionRecording stopSessionRecording sessionRecordingStarted captureException loadToolbar get_property getSessionProperty createPersonProfile opt_in_capturing opt_out_capturing has_opted_in_capturing has_opted_out_capturing clear_opt_in_out_capturing debug getPageViewId captureTraceFeedback captureTraceMetric".split(" "),n=0;n<o.length;n++)g(u,o[n]);e._i.push([i,s,a])},e.__SV=1)}(document,window.posthog||[]);
(function () {
    var cfg = <?= $json($cfg) ?>;
    // strip ?query and #hash from every URL that is sent (patient ids, searches, reference numbers)
    var clean = function (u) { if (typeof u !== 'string') return u; return u.split('#')[0].split('?')[0]; };
    cfg.before_send = function (ev) {
        if (!ev || !ev.properties) return ev;
        ['$current_url', '$referrer', '$initial_current_url', '$initial_referrer', '$prev_pageview_pathname'].forEach(function (k) {
            if (ev.properties[k]) ev.properties[k] = clean(ev.properties[k]);
        });
        if (ev.properties.$set) ['$current_url', '$initial_current_url', '$referrer'].forEach(function (k) { if (ev.properties.$set[k]) ev.properties.$set[k] = clean(ev.properties.$set[k]); });
        if (ev.properties.$set_once) ['$initial_current_url', '$initial_referrer'].forEach(function (k) { if (ev.properties.$set_once[k]) ev.properties.$set_once[k] = clean(ev.properties.$set_once[k]); });
        return ev;
    };
    posthog.init(<?= $json($key) ?>, cfg);
    posthog.register(<?= $json($props) ?>);
})();
</script>
<?php
    }
}
