<?php

namespace App\Helpers;

/**
 * Class UserHelper
 * @package App\Helpers
 */
class UserHelper
{
    /**
     * Pass $translations when formatting many names in a loop, to avoid fetching them on every call.
     */
    public static function getFullName($lastName, $firstName, $languageId, ?array $translations = null)
    {
        $translations ??= TranslationHelper::getTranslations($languageId);
        $fullNameFormat = $translations['common.user.full_name'] ?? '${lastName} ${firstName}';
        return strtr($fullNameFormat, [
            '${lastName}'  => $lastName,
            '${firstName}' => $firstName,
        ]);
    }
}