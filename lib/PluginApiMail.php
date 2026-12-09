<?php

declare(strict_types=1);

/**
 * PluginApi facade: Mail. PluginApi keeps the public methods and delegates here; capability
 * checks go through PluginApiContext. Plugins never construct this class.
 */
final class PluginApiMail extends PluginApiPart
{
    /**
     * @param string|list<string> $to
     * @param array{reply_to?: string, from_name?: string} $opts
     */
    public function mail(string|array $to, string $subject, string $html, string $text = '', array $opts = []): bool
    {
        $this->requireCapability('mail');
        return Mailer::send($this->pluginId, $to, $subject, $html, $text, $opts);
    }
}
