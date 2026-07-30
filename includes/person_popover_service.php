<?php

/**
 * Person Popover Service
 *
 * Functions around the creation of people popovers
*/

/**
 * Create person popover
 * 
 * @param string $id value from the activating element's popovertarget attribute
 */
function createPersonPopover() {

/**
 * <div popover id="<?= 'pop-' . $contact['id'] ?>" class="doc-help-pop" style="min-width: 250px;">
 * <div class="d-flex flex-column">
 * <span class="mx-auto"><?= profilePlaceholder($contactName, 50) ?></span>
 * <div class="fw-semibold d-block text-truncate mx-auto"><?= htmlspecialchars($contactName) ?></div>
 * <div class="text-dark-emphasis text-truncate mx-auto"><?= htmlspecialchars($contactTitle) ?></div>
 * <div class="list-group mt-2">
 * <?php if ($hasPersonLink) : ?>
 * <a class="list-group-item list-group-item-action text-primary-emphasis" 
 * href="<?= $base ?>/person.php?id=<?= urlencode($contact['people_idir']) ?>"><i class="bi bi-person-vcard pe-2"></i>View Profile</a>
 * <?php endif; ?>    
 * <?php if ($hasPersonEmail) : ?>
 * <a class="list-group-item list-group-item-action text-primary-emphasis" 
 * href="<?= 'mailto:' . htmlspecialchars($contactEmail) ?>"><i class="bi bi-envelope pe-2"></i>Email</a>
 * <a class="list-group-item list-group-item-action text-primary-emphasis" 
 * href="https://teams.microsoft.com/l/chat/0/0?users=<?= urlencode($contactEmail) ?>"
 * target="_blank" rel="noopener"><i class="bi bi-chat-left pe-2"></i>Teams Message</a>
 * <?php endif; ?>     
 *  </div>
 * </div>
 * </div>
*/
            

}