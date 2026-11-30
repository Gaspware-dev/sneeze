<?php

declare(strict_types=1);

/**
 * A plugin's uninstall procedure could not run or threw. Nothing was removed.
 * The studio offers to retry with force, which removes core data anyway.
 */
class PluginCleanupException extends PluginException
{
}
