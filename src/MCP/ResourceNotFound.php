<?php

declare(strict_types=1);

namespace MediaWikiMcp\MCP;

use MediaWikiMcp\Tools\ToolError;

final class ResourceNotFound extends ToolError
{
    public function __construct()
    {
        parent::__construct('Resource not found');
    }
}
