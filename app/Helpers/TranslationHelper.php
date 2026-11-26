<?php

namespace App\Helpers;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;

class TranslationHelper
{
    /**
     * @param integer $language_id
     *
     * @return array
     */
    public static function getTranslations($language_id = '', $platform = 'patient_app')
    {
        $user = Auth::user();

        return self::fetch($user ? $user->language_id : $language_id, $platform);
    }

    /**
     * Translations in the language of whoever receives the text, e.g. a push. Unlike getTranslations, the signed-in
     * user (who sends it, or the backend user forwarding it) doesn't override that language; theirs is used only when
     * the recipient has none.
     *
     * @param integer|null $languageId
     * @param string $platform
     *
     * @return array
     */
    public static function getRecipientTranslations($languageId, $platform = 'patient_app')
    {
        $user = Auth::user();

        return self::fetch($languageId ?: ($user ? $user->language_id : null), $platform);
    }

    /**
     * @param integer|null $languageId
     * @param string $platform
     *
     * @return array
     */
    private static function fetch($languageId, $platform)
    {
        $translations = [];
        $requestTranslation = Http::get(env('ADMIN_SERVICE_URL') . '/translation/i18n/' . $platform, [
            'lang' => $languageId
        ]);

        if (!empty($requestTranslation) && $requestTranslation->successful()) {
            $translationData = $requestTranslation->json()['data'];
            foreach ($translationData as $translation) {
                $translations[$translation['key']] = $translation['value'];
            }
        }

        return $translations;
    }
}
