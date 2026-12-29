<?php
declare(strict_types=1);

// Older versions copied files into the store. The installers must remove those
// exact files, and nothing a merchant wrote. Uses the released files
// themselves: stand-ins hid three that the cleanup did not recognize.

namespace Zencart\PluginSupport {
    class ScriptedInstaller
    {
    }
}

namespace {
    $store = str_replace('\\', '/', sys_get_temp_dir()) . '/seekmodo-legacy-files-' . bin2hex(random_bytes(6));
    define('DIR_FS_CATALOG', $store . '/');
    define('DIR_FS_EMAIL_TEMPLATES', $store . '/email/');
    define('DIR_FS_ADMIN', $store . '/shop_admin/');
    $plugins = dirname(__DIR__) . '/zc_plugins';

    $cleanup = static function (string $plugin) use ($plugins): callable {
        $trees = glob($plugins . '/' . $plugin . '/v*', GLOB_ONLYDIR);
        usort($trees, static function (string $a, string $b): int {
            return version_compare(basename($a), basename($b));
        });
        // Both plugins name their installer class ScriptedInstaller.
        $file = end($trees) . '/Installer/ScriptedInstaller.php';
        $source = str_replace(
            ['class ScriptedInstaller extends', '__DIR__'],
            ['class ' . $plugin . 'Installer extends', var_export(dirname($file), true)],
            (string) file_get_contents($file)
        );
        eval('?>' . $source);
        $class = new ReflectionClass($plugin . 'Installer');
        $method = $class->getMethod('cleanupLegacyExternalArtifacts');
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        return static function () use ($class, $method): void {
            $method->invoke($class->newInstanceWithoutConstructor());
        };
    };
    $put = static function (string $file, string $contents) use ($store): void {
        if (!is_dir(dirname($store . '/' . $file))) {
            mkdir(dirname($store . '/' . $file), 0777, true);
        }
        file_put_contents($store . '/' . $file, $contents);
    };
    /** @return array<string, string> file => contents of everything in the store */
    $files = static function () use ($store): array {
        $found = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($store, FilesystemIterator::SKIP_DOTS)) as $file) {
            $found[substr(str_replace('\\', '/', $file->getPathname()), strlen($store) + 1)] = (string) file_get_contents($file->getPathname());
        }
        ksort($found);
        return $found;
    };
    $check = static function (string $what, array $expected) use ($files): void {
        $left = $files();
        ksort($expected);
        if ($left !== $expected) {
            fwrite(STDERR, "FAIL {$what}: found " . (implode(', ', array_keys($left)) ?: 'nothing') . "\n");
            exit(1);
        }
        echo "PASS {$what}\n";
    };

    // Chatbot v1.1.1.
    $clean = $cleanup('SeekmodoAiChatbot');
    $old = $plugins . '/SeekmodoAiChatbot/v1.1.1';
    foreach ([
        'seekmodo_ai_chat.php' => 'catalog/seekmodo_ai_chat.php',
        'seekmodo_ai_chatbot_inbox_api.php' => 'catalog/seekmodo_ai_chatbot_inbox_api.php',
        'seekmodo_ai_chatbot_portal_token.php' => 'catalog/seekmodo_ai_chatbot_portal_token.php',
        'email/email_template_seekmodo_ai_chatbot_reply.html' => 'catalog/email/email_template_seekmodo_ai_chatbot_reply.html',
        'email/email_template_seekmodo_ai_chatbot_support.html' => 'catalog/email/email_template_seekmodo_ai_chatbot_support.html',
        'shop_admin/includes/auto_loaders/config.seekmodo_ai_chatbot_dashboard.php' => 'admin/includes/auto_loaders/config.seekmodo_ai_chatbot_dashboard.php',
        'shop_admin/includes/classes/observers/zcObserverSeekmodoAiChatbotDashboardWidget.php' => 'admin/includes/classes/observers/zcObserverSeekmodoAiChatbotDashboardWidget.php',
        'shop_admin/includes/modules/dashboard_widgets/SupportTicketsDashboardWidget.php' => 'admin/includes/modules/dashboard_widgets/SupportTicketsDashboardWidget.php',
        'shop_admin/includes/seekmodo_ai_chatbot_library.php' => 'admin/includes/seekmodo_ai_chatbot_library.php',
    ] as $copy => $source) {
        $put($copy, (string) file_get_contents($old . '/' . $source));
    }
    $clean();
    $check('every file chatbot v1.1.1 copied is removed', []);

    // The merchant put their own shop's name in one template and wrote the rest.
    $mine = [
        'email/email_template_seekmodo_ai_chatbot_reply.html' => str_replace(
            ['alt="Keep it Personal"', 'Keep it Personal</strong> &mdash; personalised &amp; engraved gifts, made in the UK'],
            ['alt="My Shop"', 'My Shop</strong> &mdash; tea and coffee'],
            (string) file_get_contents($old . '/catalog/email/email_template_seekmodo_ai_chatbot_reply.html')
        ),
        'email/email_template_seekmodo_ai_chatbot_support.html' => '<p>$EMAIL_MESSAGE_HTML</p>',
        'seekmodo_ai_chatbot_portal_token.php' => "<?php\n// Our own portal.\n",
    ];
    foreach ($mine as $file => $contents) {
        $put($file, $contents);
    }
    $clean();
    $check("the merchant's own files with those names are kept", $mine);
    foreach (array_keys($mine) as $file) {
        unlink($store . '/' . $file);
    }

    // Connector releases with each layout of the store's /v1 folder.
    $clean = $cleanup('Seekmodo');
    foreach (['v1.3.98', 'v1.3.100', 'v1.3.105'] as $version) {
        $catalog = $plugins . '/Seekmodo/' . $version . '/catalog';
        foreach (array_merge(glob($catalog . '/numinix_seekmodo_*.php'), glob($catalog . '/v1/{,.}[!.]*', GLOB_BRACE), glob($catalog . '/v1/suggest/{,.}[!.]*', GLOB_BRACE)) as $source) {
            if (is_file($source)) {
                $put(substr($source, strlen($catalog) + 1), (string) file_get_contents($source));
            }
        }
        if (is_dir($store . '/v1/suggest')) {
            // v1.3.101 and later moved the folder aside.
            foreach (['index.php', '.htaccess'] as $file) {
                if (is_file($catalog . '/v1/suggest/' . $file)) {
                    $put('v1/suggest.dirbak.20261118093000/' . $file, (string) file_get_contents($catalog . '/v1/suggest/' . $file));
                }
            }
        } else {
            $put('v1/suggest', (string) file_get_contents($catalog . '/v1/suggest.php'));
        }
        $clean();
        $check("every file connector {$version} copied is removed", []);
        if (is_dir($store . '/v1')) {
            fwrite(STDERR, "FAIL the empty v1 folder of {$version} is left\n");
            exit(1);
        }
    }
    $mine = ['v1/.htaccess' => "Options -Indexes\n", 'v1/suggest/index.php' => "<?php\n// Our own API.\n"];
    foreach ($mine as $file => $contents) {
        $put($file, $contents);
    }
    $clean();
    $check("the merchant's own /v1 folder is kept", $mine);
}
