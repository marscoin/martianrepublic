<?php

namespace App\Includes;

/**
 * Proposal text is stored as plain Markdown without HTML. The same rules as
 * plain_text() in scripts/track_blockchain.py, which stores proposals seen
 * on the chain: tags are dropped (the text between them stays), a '<' that
 * could still open a tag is followed by a space so that no browser reads it
 * as one, and Markdown links to javascript:, vbscript: or data: lead nowhere.
 */
class PlainText
{
    public const PROPOSAL_TITLE_MAX = 500;

    public const PROPOSAL_DESCRIPTION_MAX = 50000;

    public static function clean(mixed $value, int $limit): string
    {
        if (! is_string($value)) {
            return '';
        }
        $text = str_replace(["\r\n", "\r"], "\n", $value);
        $text = preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', '', $text) ?? '';
        $text = preg_replace('#<((?:https?|ipfs)://[^<>\s]+)>#iu', '$1', $text) ?? '';
        for ($pass = 0; $pass < 5; $pass++) {
            $stripped = preg_replace('#<(?=[A-Za-z/!?])[^<>]*>#u', '', $text) ?? '';
            if ($stripped === $text) {
                break;
            }
            $text = $stripped;
        }
        $text = preg_replace('#<(?=[A-Za-z/!?])#u', '< ', $text) ?? '';
        $text = preg_replace('/(\]\(\s*<?\s*|^[ \t]{0,3}\[[^\]\n]*\]:[ \t]*<?[ \t]*)(?:javascript|vbscript|data)[ \t]*:/imu', '$1#', $text) ?? '';

        return mb_substr(trim($text), 0, $limit);
    }
}
