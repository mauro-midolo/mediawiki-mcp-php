<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tests\Support;

/** Thrown inside MockWiki to produce a MediaWiki {"error": {"code": ...}} response. */
final class ApiError extends \RuntimeException
{
}
