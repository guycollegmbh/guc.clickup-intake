<?php

namespace App\Console\Commands;

use App\Models\Setting;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Writes the add-in-only XML manifest of the Outlook sidebar (E12) for the M365 Admin Center
 * («Integrated Apps»). All URLs come from APP_URL. The add-in id is created once and kept in
 * `settings`: a new id would be a different add-in for Microsoft 365.
 */
#[Signature('intake:addin-manifest
    {--output= : Path of the manifest file (default storage/app/outlook-addin-manifest.xml)}')]
#[Description('Write the manifest of the Outlook sidebar for the Microsoft 365 Admin Center')]
class AddinManifest extends Command
{
    public const SETTING_ADDIN_ID = 'outlook_addin.id';

    public const ICON_SIZES = [16, 25, 32, 48, 50, 64, 75, 80, 96, 128, 144];

    public function handle(): int
    {
        $appUrl = rtrim((string) config('app.url'), '/');
        $host = parse_url($appUrl, PHP_URL_HOST);

        if (! str_starts_with($appUrl, 'https://') && ! in_array($host, ['localhost', '127.0.0.1'], true)) {
            $this->error("Outlook lädt die Sidebar nur über https. APP_URL prüfen: {$appUrl}");

            return self::FAILURE;
        }

        $path = (string) ($this->option('output') ?: storage_path('app/outlook-addin-manifest.xml'));
        $version = (string) config('intake.outlook_addin.version');

        File::ensureDirectoryExists(dirname($path));
        File::put($path, self::render($appUrl, self::addinId(), $version));

        $this->info("Manifest geschrieben: {$path}");
        $this->line("Version {$version}. Im Microsoft 365 Admin Center unter Einstellungen, Integrierte Apps, «Benutzerdefinierte Apps hochladen».");
        $this->line('Nach einer Änderung die Version in config/intake.php erhöhen und das Manifest dort aktualisieren.');

        return self::SUCCESS;
    }

    public static function render(string $appUrl, string $id, string $version): string
    {
        $base = $appUrl.'/outlook-addin';

        return '<?xml version="1.0" encoding="UTF-8"?>'."\n".ltrim(view('outlook-addin.manifest', [
            'id' => $id,
            'version' => $version,
            'name' => 'ClickUp-Intake',
            'appUrl' => $appUrl,
            'taskpaneUrl' => $base.'/taskpane.html',
            'iconSizes' => self::ICON_SIZES,
            'icon' => fn (int $size): string => "{$base}/icon-{$size}.png",
        ])->render());
    }

    private static function addinId(): string
    {
        $id = Setting::get(self::SETTING_ADDIN_ID);

        if (! Str::isUuid((string) $id)) {
            $id = (string) Str::uuid();
            Setting::put(self::SETTING_ADDIN_ID, $id);
        }

        return (string) $id;
    }
}
