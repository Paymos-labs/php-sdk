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
        'zh-hant-tw' => 'en',
        'zh_Hant_TW' => 'en',
        'zh-Hant-HK' => 'en',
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

function test_php_sdk_src_contains_no_php8_string_builtins(): void
{
    $srcDir = dirname(__DIR__, 2) . '/src';
    if (!is_dir($srcDir)) {
        throw new RuntimeException("PHP SDK src directory not found: {$srcDir}");
    }

    $forbidden = array(
        'str_starts_with' => true,
        'str_ends_with' => true,
        'str_contains' => true,
    );
    $fullyQualifiedToken = defined('T_NAME_FULLY_QUALIFIED') ? constant('T_NAME_FULLY_QUALIFIED') : -1;
    $nullsafeOperatorToken = defined('T_NULLSAFE_OBJECT_OPERATOR') ? constant('T_NULLSAFE_OBJECT_OPERATOR') : -1;

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($srcDir, FilesystemIterator::SKIP_DOTS)
    );

    $scannedFiles = 0;
    $violations = array();

    foreach ($iterator as $file) {
        if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
            continue;
        }

        $path = $file->getPathname();
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException("Unable to read PHP SDK source file: {$path}");
        }

        $scannedFiles++;
        $significant = array();
        foreach (token_get_all($contents) as $token) {
            if (
                is_array($token)
                && ($token[0] === T_WHITESPACE || $token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)
            ) {
                continue;
            }
            $significant[] = $token;
        }

        $total = count($significant);
        for ($i = 0; $i < $total; $i++) {
            $token = $significant[$i];
            if (!is_array($token)) {
                continue;
            }

            $tokenId = $token[0];
            if ($tokenId === $fullyQualifiedToken) {
                $name = strtolower(ltrim($token[1], '\\'));
            } elseif ($tokenId === T_STRING) {
                $name = strtolower($token[1]);
            } else {
                continue;
            }

            if (!isset($forbidden[$name])) {
                continue;
            }

            $next = $i + 1 < $total ? $significant[$i + 1] : null;
            if ($next !== '(') {
                continue;
            }

            $prev = $i > 0 ? $significant[$i - 1] : null;
            $prevPrev = $i > 1 ? $significant[$i - 2] : null;
            if ($tokenId === T_STRING) {
                if (
                    is_array($prev)
                    && (
                        $prev[0] === T_OBJECT_OPERATOR
                        || $prev[0] === T_DOUBLE_COLON
                        || $prev[0] === $nullsafeOperatorToken
                        || $prev[0] === T_FUNCTION
                    )
                ) {
                    continue;
                }
                if ($prev === '&' && is_array($prevPrev) && $prevPrev[0] === T_FUNCTION) {
                    continue;
                }
                if (
                    is_array($prev)
                    && $prev[0] === T_NS_SEPARATOR
                    && is_array($prevPrev)
                    && ($prevPrev[0] === T_STRING || $prevPrev[0] === T_NAMESPACE)
                ) {
                    continue;
                }
            }

            $relativePath = ltrim(str_replace('\\', '/', substr($path, strlen($srcDir))), '/');
            $violations[] = sprintf('%s:%d calls %s()', $relativePath, $token[2], $name);
        }
    }

    if ($scannedFiles === 0) {
        throw new RuntimeException("No PHP files scanned under {$srcDir}");
    }

    if ($violations !== array()) {
        throw new RuntimeException(
            "PHP 8+ string builtins are forbidden in plugins/php-sdk/src/ for PHP 7.4 compatibility:\n"
            . implode("\n", $violations)
        );
    }
}
