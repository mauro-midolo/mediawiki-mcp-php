<?php

declare(strict_types=1);

namespace MediaWikiMcp\Auth;

/**
 * MCP-side permissions. A principal's effective permissions are the
 * intersection of its profile, the server allow_* switches and, at call time,
 * the rights of the MediaWiki account (see ToolContext::requireWikiRight()).
 */
final class Permissions
{
    public const READ = 'read';
    public const EDIT = 'edit';
    public const MOVE = 'move';
    public const UPLOAD = 'upload';
    public const RESTORE = 'restore';
    public const DELETE = 'delete';

    public const ALL = [self::READ, self::EDIT, self::MOVE, self::UPLOAD, self::RESTORE, self::DELETE];

    /** MediaWiki user rights required for each permission. */
    public const WIKI_RIGHTS = [
        self::READ => ['read'],
        self::EDIT => ['edit'],
        self::MOVE => ['move'],
        self::UPLOAD => ['upload'],
        self::RESTORE => ['edit'],
        self::DELETE => ['delete'],
    ];

    /** @return array<string, list<string>> */
    public static function defaultProfiles(): array
    {
        return [
            'read-only' => [self::READ],
            'editor' => [self::READ, self::EDIT, self::MOVE, self::UPLOAD],
            'administrator' => self::ALL,
        ];
    }
}
