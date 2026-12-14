<?php

declare(strict_types=1);

use Pig\CodingAgent\Extensions\ExtensionApi;
use PigAntigravity\Acp\Extension;

spl_autoload_register(static function (string $class): void {
    $prefix = 'PigAntigravity\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    // The old wire client is not an extension API. In particular a companion package
    // must not use it to reintroduce private HTTP calls behind this ACP provider.
    if (!str_starts_with($relative, 'Acp/') && !in_array($relative, [
        'Grouping', 'Models', 'Redaction', 'WebFetch/Document', 'WebFetch/DocumentLimitError',
        'WebFetch/Fences', 'WebFetch/Markdown', 'WebFetch/Media', 'WebFetch/PublicUrl',
        'WebFetch/SavedPage', 'WebFetch/Text', 'WebFetch/Turndown', 'WebFetch/Url',
    ], true)) {
        return;
    }
    $file = dirname(__DIR__) . '/src/' . $relative . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

return static function (ExtensionApi $pig): void {
    (new Extension($pig))->register();
};
