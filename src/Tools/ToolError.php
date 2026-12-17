<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tools;

/**
 * An expected failure reported to the client as a tool result with isError=true.
 * Messages must be safe to show: no secrets, no stack traces.
 */
class ToolError extends \RuntimeException
{
}
