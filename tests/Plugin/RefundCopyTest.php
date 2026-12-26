<?php

declare(strict_types=1);

use Paymos\Plugin\RefundCopy;

function test_refund_copy_resolves_whmcs_aliases_and_compound_bcp47_tags(): void
{
    $cases = array(
        'en' => 'en',
        'en_US' => 'en',
        'english' => 'en',
        'ru' => 'ru',
        'ru_RU' => 'ru',
        'russian' => 'ru',
        'de' => 'de',
        'de-DE' => 'de',
        'german' => 'de',
        'es' => 'es',
        'es_ES' => 'es',
        'spanish' => 'es',
        'tr' => 'tr',
        'tr_TR' => 'tr',
        'turkish' => 'tr',
        'zh' => 'zh',
        'zh-Hans' => 'zh',
        'zh_CN' => 'zh',
        'zh-SG' => 'zh',
        'zh_TW' => 'en',
        'zh-Hant' => 'en',
        'zh-Hant-TW' => 'en',
        'zh-HK' => 'en',
        'zh-MO' => 'en',
        'chinese' => 'zh',
        'xx-YY' => 'en',
    );

    foreach ($cases as $input => $expected) {
        $actual = RefundCopy::locale($input);
        if ($actual !== $expected) {
            throw new RuntimeException("RefundCopy::locale('{$input}') returned '{$actual}', expected '{$expected}'");
        }
    }
}

function test_refund_copy_has_identical_non_empty_keys_across_all_locales(): void
{
    $en = RefundCopy::labels('en');
    $enKeys = array_keys($en);
    sort($enKeys);

    foreach (array('ru', 'de', 'es', 'tr', 'zh') as $locale) {
        $labels = RefundCopy::labels($locale);
        $keys = array_keys($labels);
        sort($keys);
        if ($keys !== $enKeys) {
            throw new RuntimeException("RefundCopy::labels('{$locale}') key set differs from English.");
        }
        foreach ($labels as $key => $value) {
            if (!is_string($value) || trim($value) === '') {
                throw new RuntimeException("RefundCopy::labels('{$locale}')['{$key}'] is blank.");
            }
        }
    }
}
