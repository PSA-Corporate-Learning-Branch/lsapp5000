<?php
require_once __DIR__ . '/auth.php';

/**
 * Person Popover Service
 *
 * Functions around the creation of people popovers
*/

$base = APP_BASE_PATH;

/**
 * Create person popover
 * 
 * @param string $id    value from the activating element's popovertarget attribute
 * @param string $name  person's full name, having been passed through displayName if required fields are available
 * @param string $title *optional* person's title if available
 * @param string $email *optional* person's email if available
 * @param string $idir  *optional* the person's idir if they exist in the people table so we can link to their profile
 */
function createPersonPopover($id, $name, $title = '', $email = '', $idir = '') {
    
    $popName = htmlspecialchars($name);
    $popTitle = htmlspecialchars($title);
    $popEmail = htmlspecialchars($email);
    $popIdir = urlencode($idir);
    $profilePlaceholder = profilePlaceholder($popName, 50);

    $html = <<<HTML
    <div popover id="pop-$id" class="doc-help-pop" style="min-width: 250px;">
        <div class="d-flex flex-column">
            <span class="mx-auto">$profilePlaceholder</span>
            <div class="fw-semibold d-block text-truncate mx-auto">$popName</div>
            <div class="text-dark-emphasis text-truncate mx-auto">$popTitle</div>
            <div class="list-group mt-2">
    HTML;
    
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
            <a class="list-group-item list-group-item-action text-primary-emphasis" 
            href="https://teams.microsoft.com/l/chat/0/0?users=$popEmail"
            target="_blank" rel="noopener"><i class="bi bi-chat-left pe-2"></i>Teams Message</a>
        HTML;
    }
                            
    $html .= "</div></div></div>";

    return $html;

}

function createPersonProfile($personId, $personName, $personTitle = '', $personEmail = '', $personIdir = '', $personProfileImage = '') {
    $id = $personId;
    $name = htmlspecialchars($personName);
    $title = htmlspecialchars($personTitle);
    $email = htmlspecialchars($personEmail);
    $idir = urlencode($personIdir);
    $image = $personProfileImage;

    $contactClass = 'list-group-item d-inline-flex bg-tertiary-subtle rounded border px-2 py-2 my-1 align-items-center gap-2';
    
    $html = '';

    // Opening tag
    if ($email || $idir) {
        $html .= <<<HTML
            <button class="$contactClass list-group-item-action align-middle" 
            type="button" interestfor="pop-$id" popovertarget="pop-$id">
        HTML;
    }
    else {
        $html .= '<span class="$contactClass">';
    }

    // Profile image
    $html .= '<span class="flex-shrink-0">';
    if ($image) {
        $html .= <<<HTML
            <img src="$base/profile-image.php?id=$idir" 
            alt="" class="rounded-circle" width="36" height="36" style="object-fit: cover;">
        HTML;
    }
    else {
        $html .= profilePlaceholder($name, 36);
    }
    $html .= '</span>';

    // Name and title
    $html .= <<<HTML
        <div class="flex-grow-1" style="min-width: 0;">
            <div class="fw-semibold small d-block text-truncate">$name</div>
    HTML;
    if ($title) {
        $html .= <<<HTML
            <div class="text-dark-emphasis small text-truncate">$title</div>
        HTML;
    }
    $html .= '</div>';

    // Info icon
    if ($email || $idir) {
        $html .= <<<HTML
            <div class="ms-auto me-2">
                <i class="bi bi-info-circle"></i>
            </div>
        HTML;
    }

    // Closing tag
    if ($email || $idir) {
        $html .= '</button>';
        $html .= createPersonPopover($id, $personName, $personTitle, $personEmail, $personIdir);
    }
    else {
        $html .= '</span>';
    }

    return $html;

}
