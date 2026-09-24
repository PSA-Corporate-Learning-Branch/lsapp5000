<?php

require_once __DIR__ . '/auth.php';

/**
 * Person Popover Service
 *
 * createPersonProfile creates a profile card for a person with a popover
 * contact card via createPersonPopover if email or idir provided.
*/

/**
 * Create person popover contact card.
 *
 * The card will include links to email and teams message, and if they exist in the people table, a link to their profile.
 * Teams message will only be shown for @gov emails.
 *
 * Callers pass raw (unescaped) values: this function does its own escaping.
 *
 * @param string  $id           value from the activating element's popovertarget attribute
 * @param ?string $name         person's full name, having been passed through displayName if required fields are available
 * @param ?string $title        *optional* person's title if available
 * @param ?string $email        *optional* person's email if available
 * @param ?string $idir         *optional* the person's idir if they exist in the people table so we can link to their profile
 * @param ?string $profileImage *optional* person's profile image from people table
 * @param string  $additional   *optional* additional html to include in the person popover, such as badges
 *
 * @return string $html         creates the popover html for the contact card and ties to the profile's interestfor & popovertarget attributes
 */
function createPersonPopover(
    string $id,
    ?string $name,
    ?string $title = '',
    ?string $email = '',
    ?string $idir = '',
    ?string $profileImage = '',
    string $additional = ''
): string {
    $base = APP_BASE_PATH;
    $name = (string)$name;
    $title = (string)$title;
    $email = (string)$email;
    $popName = htmlspecialchars($name);
    $popTitle = htmlspecialchars($title);
    $popEmail = htmlspecialchars($email);
    $popMessage = $email && str_ends_with(strtolower($email), '@gov.bc.ca') ? rawurlencode($email) : '';
    $popIdir = urlencode((string)$idir);
    if ($profileImage) {
        $popImage = <<<HTML
            <img src="$base/profile-image.php?id=$popIdir" 
            alt="" class="rounded-circle" width="50" height="50" style="object-fit: cover;">
        HTML;
    } else {
        $popImage = profilePlaceholder($name, 50);
    }

    $html = <<<HTML
    <div popover id="pop-$id" class="doc-help-pop person-profile-pop">
        <div class="d-flex flex-column">
            <span class="mx-auto">$popImage</span>
            <div class="fw-semibold d-block text-truncate mx-auto">$popName</div>
            <div class="text-dark-emphasis d-block mx-auto text-center">$popTitle</div>
    HTML;

    if ($additional) {
        $html .= <<<HTML
            <div class="d-flex flex-wrap justify-content-center pt-1">
                $additional
            </div>
        HTML;
    }

    $html .= '<div class="list-group mt-2">';

    if ($popIdir) {
        $html .= <<<HTML
            <a class="list-group-item list-group-item-action text-primary-emphasis" 
            href="$base/person.php?id=$popIdir"><i class="bi bi-person-vcard pe-2"></i>View Profile</a>           
        HTML;
    }

    if ($popEmail) {
        $html .= <<<HTML
            <a class="list-group-item list-group-item-action text-primary-emphasis" 
            href="mailto:$popEmail"><i class="bi bi-envelope pe-2"></i>Email</a>
        HTML;
    }

    if ($popMessage) {
        $html .= <<<HTML
            <a class="list-group-item list-group-item-action text-primary-emphasis" 
            href="https://teams.microsoft.com/l/chat/0/0?users=$popMessage"
            target="_blank" rel="noopener"><i class="bi bi-chat-left pe-2"></i>Teams Message</a>
        HTML;
    }

    $html .= "</div></div></div>";

    return $html;
}

/**
 * Create person profile card with a popover contact card if email or idir provided
 *
 * Note: idir should only be provided from the people table as it's used to link to their profile
 *
 * Callers pass raw (unescaped) values: this function does its own escaping, and
 * hands the raw values on to createPersonPopover() so nothing is escaped twice.
 *
 * @param ?string $personName         person's full name, having been passed through displayName if required fields are available
 * @param ?string $personTitle        *optional* person's title if available
 * @param ?string $personEmail        *optional* person's email if available
 * @param ?string $personIdir         *optional* the person's idir if they exist in the people table so we can link to their profile
 * @param ?string $personProfileImage *optional* person's profile image from people table
 * @param string  $additionalProfile  *optional* additional html for the card itself, such as a button or
 *                                    role badges. Always visible at every width -- never wrap it in a
 *                                    responsive-hide class (#456). Spacing is the slot's job, so pass
 *                                    bare elements without margin utilities.
 * @param string  $additionalPopover  *optional* additional html to include in the popover, such as badges
 *
 * @return string $html               creates the person profile html, with contact popover if fields included
 */
function createPersonProfile(
    ?string $personName,
    ?string $personTitle = '',
    ?string $personEmail = '',
    ?string $personIdir = '',
    ?string $personProfileImage = '',
    string $additionalProfile = '',
    string $additionalPopover = '',
    ?string $profileKey = null
): string {
    $base = APP_BASE_PATH;
    static $profileCounter = 0;
    $id = $profileKey ?? (string) $profileCounter++;
    $rawName = (string)$personName;
    $rawTitle = (string)$personTitle;
    $name = htmlspecialchars($rawName);
    $title = htmlspecialchars($rawTitle);
    $email = filter_var((string)$personEmail, FILTER_VALIDATE_EMAIL) ? trim((string)$personEmail) : '';
    $idir = urlencode((string)$personIdir);
    $image = $personProfileImage;


    $html = <<<HTML
        <div class="list-group-item list-group-item-action d-block d-xl-inline-flex text-truncate rounded border shadow-sm px-2 py-2 my-1">
    HTML;

    // Opening tag
    if ($email || $idir) {
        $html .= <<<HTML
            <button class="btn d-flex flex-grow-1 align-items-center gap-2 m-0 p-0 border-0 w-100"
            type="button" interestfor="pop-$id" popovertarget="pop-$id" style="min-width: 0;">
        HTML;
    } else {
        $html .= <<<HTML
            <span class="d-flex align-items-center gap-2 w-100">
        HTML;
    }

    // Profile image
    $html .= '<span class="flex-shrink-0">';
    if ($image) {
        $html .= <<<HTML
            <img src="$base/profile-image.php?id=$idir" 
            alt="" class="rounded-circle" width="36" height="36" style="object-fit: cover;">
        HTML;
    } else {
        $html .= profilePlaceholder($rawName, 36);
    }
    $html .= '</span>';

    if ($email || $idir) {
        $infoIcon = '<span class="text-secondary" style="font-size: smaller;"><i class="bi bi-info-circle"></i></span>';
    } else {
        $infoIcon = '';
    }

    // Name and title
    $html .= <<<HTML
        <div class="flex-grow-1" style="min-width: 0;">
            <div class="text-start fw-semibold small d-block text-truncate">$name $infoIcon</div>
    HTML;
    if ($title) {
        $html .= <<<HTML
            <div class="text-start text-dark-emphasis small d-block text-truncate">$title</div>
        HTML;
    }
    $html .= '</div>';

    // Closing tag
    if ($email || $idir) {
        $html .= '</button>';
        $html .= createPersonPopover((string)$id, $rawName, $rawTitle, $email, $personIdir, $personProfileImage, $additionalPopover);
    } else {
        $html .= '</span>';
    }

    if ($additionalProfile) {
        // This slot carries actions as well as badges, so it must never be
        // responsively hidden: a `d-none d-xl-*` wrapper here is what made the
        // Claim button unreachable below 1200px (#456). The slot owns its own
        // spacing — gap between items, and a top margin only while the card is
        // stacked — so callers pass bare content with no margin utilities.
        $html .= <<<HTML
            <div class="d-flex flex-wrap align-items-center gap-1 justify-content-center justify-content-xl-end mt-1 mt-xl-0">
                $additionalProfile
            </div>
        HTML;
    }

    $html .= '</div>';

    return $html;
}
