<?php

namespace Admidio\Events\Service;

use Admidio\Categories\Entity\Category;
use Admidio\Infrastructure\Database;
use Admidio\Infrastructure\Exception;
use Admidio\Organizations\Entity\Organization;
use Admidio\Roles\Entity\RolesRights;
use Admidio\Users\Entity\User;

/**
 * Decide whether the token-free public event subscription may be offered.
 *
 * External calendar clients do not send an Admidio session, so the public webcal export must
 * represent what a guest can see. This is independent of whether the current visitor is signed
 * in: members only get the public subscription when the entire view they see is public too.
 * An aggregate view without any visible event calendar is not public and does not offer the
 * subscription.
 */
final class EventSubscribeAccess
{
    /**
     * Check whether the public subscription may be offered for the selected event view.
     *
     * @param Database $database Database connection used to read category permissions.
     * @param Organization $organization Organization whose events module settings apply.
     * @param User $user Current visitor whose visible event calendars define the view.
     * @param string $categoryUuid Selected calendar UUID, or an empty string for all visible calendars.
     * @return bool True if the events module is public and every visible calendar in the view is public.
     * @throws Exception If loading the visible categories or category permissions fails.
     */
    public static function isPublicSubscription(
        Database $database,
        Organization $organization,
        User $user,
        string $categoryUuid = ''
    ): bool {
        if ($organization->getSettingsManager()->getInt('events_module_enabled') !== 1) {
            return false;
        }

        $visibleCategoryIds = $user->getAllVisibleCategories('EVT');
        if (count($visibleCategoryIds) === 0) {
            return false;
        }

        if ($categoryUuid !== '') {
            $category = new Category($database);
            if (!$category->readDataByUuid($categoryUuid)) {
                return false;
            }

            $categoryId = (int)$category->getValue('cat_id');
            // Checking against the visible event calendars also rejects categories from another
            // organization, categories of another type and calendars the visitor may not view.
            if (!in_array($categoryId, $visibleCategoryIds, true)) {
                return false;
            }

            $visibleCategoryIds = array($categoryId);
        }

        foreach ($visibleCategoryIds as $categoryId) {
            if (count((new RolesRights($database, 'category_view', (int)$categoryId))->getRolesIds()) > 0) {
                return false;
            }
        }

        return true;
    }
}
