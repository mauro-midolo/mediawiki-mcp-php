<?php

declare(strict_types=1);

namespace MediaWikiMcp\MediaWiki;

use MediaWikiMcp\Tools\ToolError;

/** A MediaWiki API error, exposed with its error code and a safe hint only. */
final class ApiException extends ToolError
{
    private const HINTS = [
        'readapidenied' => 'The wiki account cannot read through the API.',
        'permissiondenied' => 'The wiki account lacks the required right.',
        'protectedpage' => 'The page is protected.',
        'cascadeprotected' => 'The page is protected by cascading protection.',
        'editconflict' => 'Edit conflict: the page changed. Read it again.',
        'missingtitle' => 'The page does not exist.',
        'nosuchrevid' => 'The revision does not exist.',
        'badtoken' => 'The session token expired. Retry the operation.',
        'assertuserfailed' => 'The wiki session expired or login failed.',
        'assertbotfailed' => 'The wiki account is not a bot.',
        'maxlag' => 'The wiki database is lagged. Try again later.',
        'ratelimited' => 'The wiki rate limit was reached. Wait before retrying.',
        'blocked' => 'The wiki account is blocked.',
        'autoblocked' => 'The server address is blocked on the wiki.',
        'readonly' => 'The wiki is in read-only mode.',
        'unknown_action' => 'This MediaWiki version or configuration does not support the operation.',
        'badvalue' => 'This MediaWiki version or configuration does not support a parameter value.',
        'unknown_qppage' => 'This MediaWiki version does not provide the report.',
        'mimesearchdisabled' => 'MIME search is disabled on this wiki.',
        'search-backend-error' => 'The search backend is unavailable.',
        'search-title-disabled' => 'Title search is disabled on this wiki.',
        'search-text-disabled' => 'Text search is disabled on this wiki.',
        'articleexists' => 'The destination page already exists.',
        'fileexists-no-change' => 'The file already exists.',
        'nosuchsection' => 'The section does not exist.',
        'invalidtitle' => 'Invalid title.',
        'invalidsection' => 'Invalid section.',
        'toomanyvalues' => 'Too many values in one request.',
    ];

    public function __construct(public readonly string $apiCode, string $hint = '')
    {
        $code = substr(preg_replace('/[^A-Za-z0-9_-]/', '', $apiCode) ?? 'error', 0, 80);
        $text = 'MediaWiki: ' . $code;
        $hint = $hint !== '' ? $hint : (self::HINTS[$code] ?? '');
        parent::__construct($hint !== '' ? $text . '. ' . $hint : $text);
    }

    public function isUnsupported(): bool
    {
        return in_array($this->apiCode, ['unknown_action', 'badvalue', 'unknown_qppage', 'unrecognizedparams', 'paramvalidationfailed'], true)
            || str_starts_with($this->apiCode, 'unknown_');
    }
}
