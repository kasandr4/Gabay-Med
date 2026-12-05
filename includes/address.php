<?php
// includes/address.php
//
// One set of rules for a patient's address (2026-09-30), shared by Create
// Account (register.php), the patient's My Profile (patient/profile.php)
// and the front desk's walk-in registration (staff/walk-in.php).
//
// The address is picked from the official PSGC lists - Region > Province >
// City / Municipality > Barangay (assets/js/address-picker.js) - plus
// House No. / Street and Postal Code. Parts are stored in their own columns
// (045_structured_address.sql) and users.address keeps the full one-line
// address built from them, which is what every other page shows.
//
// Rules: every part required, except Province for Metro Manila (NCR has
// no provinces); Postal Code is 4 digits; the barangay's PSGC code is kept
// only when it looks like one (9-12 digits).

const ADDRESS_PARTS = ['street', 'barangay', 'city', 'province', 'region', 'postal_code'];
const ADDRESS_MAX = ['street' => 150, 'barangay' => 100, 'city' => 100, 'province' => 100, 'region' => 100];

/**
 * The address parts from a submitted form (address_street, address_city,
 * ...): ['parts' => [...], 'psgc' => ?string, 'full' => string].
 */
function address_from_request(array $src): array
{
    $parts = [];
    foreach (ADDRESS_PARTS as $part) {
        $parts[$part] = trim(preg_replace('/\s+/', ' ', (string) ($src['address_' . $part] ?? '')));
    }
    $psgc = preg_match('/^\d{9,12}$/', (string) ($src['address_psgc_code'] ?? '')) ? (string) $src['address_psgc_code'] : null;
    return ['parts' => $parts, 'psgc' => $psgc, 'full' => address_compose($parts)];
}

/** "123 Rizal St., Wawa, Pinamalayan, Oriental Mindoro 5208" */
function address_compose(array $parts): string
{
    $line = implode(', ', array_filter([
        $parts['street'] ?? '',
        $parts['barangay'] ?? '',
        $parts['city'] ?? '',
        $parts['province'] ?? '',
    ], fn($v) => $v !== ''));
    $zip = $parts['postal_code'] ?? '';
    return trim($line . ($zip !== '' ? ' ' . $zip : ''));
}

/** Nothing at all was entered. */
function address_is_blank(array $parts): bool
{
    return implode('', $parts) === '';
}

function address_is_ncr(string $region): bool
{
    return preg_match('/national capital|metro manila|\bncr\b/i', $region) === 1;
}

/**
 * Problems, keyed by form field (address_region, address_postal_code ...).
 * Empty array = fine. 'summary' (when present) is a one-line message for
 * the error list at the top of a form.
 */
function address_errors(array $parts): array
{
    $errors = [];
    $missing = [];
    if ($parts['region'] === '') $missing['address_region'] = 'region';
    if ($parts['province'] === '' && !address_is_ncr($parts['region'])) $missing['address_province'] = 'province';
    if ($parts['city'] === '') $missing['address_city'] = 'city / municipality';
    if ($parts['barangay'] === '') $missing['address_barangay'] = 'barangay';
    if ($parts['street'] === '') $missing['address_street'] = 'house no. / street';
    foreach ($missing as $field => $label) {
        $errors[$field] = 'Required.';
    }
    if ($missing) {
        $errors['summary'] = 'Please complete the address: ' . implode(', ', $missing) . '.';
    }

    if ($parts['postal_code'] === '') {
        $errors['address_postal_code'] = 'Postal code is required.';
    } elseif (!preg_match('/^\d{4}$/', $parts['postal_code'])) {
        $errors['address_postal_code'] = 'Postal code must be 4 digits (e.g. 5208).';
    }
    foreach (ADDRESS_MAX as $part => $max) {
        if (mb_strlen($parts[$part]) > $max) {
            $errors['address_' . $part] = 'Too long - please shorten the ' . $part . '.';
        }
    }
    return $errors;
}

/** Column => value for an UPDATE/INSERT (empty parts saved as NULL). */
function address_columns(array $address): array
{
    $p = $address['parts'];
    $n = fn($v) => $v !== '' ? $v : null;
    return [
        'address' => $address['full'] !== '' ? $address['full'] : null,
        'address_street' => $n($p['street']),
        'address_barangay' => $n($p['barangay']),
        'address_city' => $n($p['city']),
        'address_province' => $n($p['province']),
        'address_region' => $n($p['region']),
        'address_postal_code' => $n($p['postal_code']),
        'address_psgc_code' => $address['psgc'],
    ];
}

/**
 * Prints the address picker (Profile and Walk-in; Create Account has its own
 * copy of the same markup in its card layout). $values: current parts
 * (street, barangay, city, province, region, postal_code, psgc_code), e.g.
 * from the database; the picker re-selects them by name. $options:
 *   form       - form="" attribute for every field (fields outside the form)
 *   required   - mark parts required (default true)
 *   defaults   - preselect MIMAROPA / Oriental Mindoro when empty (default true)
 *   disabled   - start disabled (Profile view mode)
 *   finder     - 'full' (Use my current location + Search a place) or
 *                'search' (search only); the page also loads
 *                assets/js/location-finder.js. Default: none.
 */
function render_address_picker(array $values, array $options = []): void
{
    $form = isset($options['form']) ? ' form="' . htmlspecialchars($options['form']) . '"' : '';
    $required = ($options['required'] ?? true);
    $req = $required ? '<span class="addr-req">*</span>' : '';
    $disabled = !empty($options['disabled']) ? ' disabled' : '';
    $defaults = ($options['defaults'] ?? true) ? ' data-default-region="MIMAROPA" data-default-province="Oriental Mindoro"' : '';
    $v = fn($k) => htmlspecialchars((string) ($values[$k] ?? ''));
    $levels = [
        'region' => ['Region', 'Select region'],
        'province' => ['Province', 'Select province'],
        'city' => ['City / Municipality', 'Select city / municipality'],
        'barangay' => ['Barangay', 'Select barangay'],
    ];
?>
    <div class="addr-picker" data-address-picker<?php echo $defaults . ($required ? '' : ' data-address-optional'); ?>>
        <?php if (!empty($options['finder'])): ?>
            <div data-location-finder data-mode="<?php echo $options['finder'] === 'search' ? 'search' : 'full'; ?>"></div>
        <?php endif; ?>
        <div class="addr-picker-head">
            <span class="addr-hint addr-status" aria-live="polite"></span>
        </div>
        <div class="addr-grid">
            <?php foreach ($levels as $lvl => [$label, $placeholder]): ?>
                <div class="addr-field addr-level" data-level="<?php echo $lvl; ?>">
                    <label for="addr_<?php echo $lvl; ?>_select"><?php echo $label . $req; ?></label>
                    <select id="addr_<?php echo $lvl; ?>_select" class="addr-select" <?php echo $lvl === 'region' && $required ? 'required' : 'disabled'; ?><?php echo $disabled; ?>>
                        <option value=""><?php echo $placeholder; ?></option>
                    </select>
                    <input type="hidden" class="addr-text" name="address_<?php echo $lvl; ?>" maxlength="100" placeholder="<?php echo $label; ?>" value="<?php echo $v($lvl); ?>" hidden<?php echo $form . $disabled; ?>>
                    <input type="hidden" class="addr-code" name="address_<?php echo $lvl; ?>_code" value="" <?php echo $form; ?>>
                </div>
            <?php endforeach; ?>
        </div>
        <input type="hidden" class="addr-psgc" name="address_psgc_code" value="<?php echo $v('psgc_code'); ?>" <?php echo $form; ?>>
        <div class="addr-grid addr-grid-street">
            <div class="addr-field">
                <label for="address_street">House No. / Street / Purok<?php echo $req; ?></label>
                <input type="text" id="address_street" name="address_street" placeholder="e.g. 123 Rizal St., Purok 2" maxlength="150" value="<?php echo $v('street'); ?>" <?php echo ($required ? ' required' : '') . $form . $disabled; ?> autocomplete="address-line1">
            </div>
            <div class="addr-field">
                <label for="address_postal_code">Postal Code<?php echo $req; ?></label>
                <input type="text" id="address_postal_code" class="addr-postal" name="address_postal_code" placeholder="5208" maxlength="4" inputmode="numeric" pattern="\d{4}" title="4 digits, e.g. 5208" value="<?php echo $v('postal_code'); ?>" <?php echo ($required ? ' required' : '') . $form . $disabled; ?> autocomplete="postal-code">
            </div>
        </div>
    </div>
<?php
}
