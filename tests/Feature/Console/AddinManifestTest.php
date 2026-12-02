<?php

use App\Console\Commands\AddinManifest;
use App\Models\Setting;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

beforeEach(function () {
    config(['app.url' => 'https://intake.guycolle.services']);
    $this->manifestPath = sys_get_temp_dir().'/intake-manifest-'.Str::random(8).'.xml';
});

afterEach(function () {
    File::delete($this->manifestPath);
});

function manifestXml(string $path): SimpleXMLElement
{
    $xml = simplexml_load_string(File::get($path));
    expect($xml)->not->toBeFalse();

    return $xml;
}

it('writes a well-formed add-in-only manifest with URLs from APP_URL', function () {
    $this->artisan('intake:addin-manifest', ['--output' => $this->manifestPath])
        ->expectsOutputToContain('Manifest geschrieben')
        ->assertSuccessful();

    $content = File::get($this->manifestPath);
    $xml = manifestXml($this->manifestPath);

    expect(str_starts_with($content, '<?xml version="1.0" encoding="UTF-8"?>'))->toBeTrue()
        ->and((string) $xml->Id)->toBe(Setting::get(AddinManifest::SETTING_ADDIN_ID))
        ->and(Str::isUuid((string) $xml->Id))->toBeTrue()
        ->and((string) $xml->Version)->toBe(config('intake.outlook_addin.version'))
        ->and((string) $xml->Permissions)->toBe('ReadItem')
        ->and((string) $xml->AppDomains->AppDomain)->toBe('https://intake.guycolle.services')
        ->and($content)->toContain('<SourceLocation DefaultValue="https://intake.guycolle.services/outlook-addin/taskpane.html"/>')
        ->and($content)->toContain('xsi:type="MessageReadCommandSurface"')
        ->and($content)->toContain('<MobileFormFactor>')
        ->and($content)->toContain('<SupportsPinning>true</SupportsPinning>')
        ->and($content)->toContain('DefaultValue="An ClickUp"')
        ->and($content)->not->toContain('http://intake');
});

it('points only to icons that exist', function () {
    $this->artisan('intake:addin-manifest', ['--output' => $this->manifestPath])->assertSuccessful();

    preg_match_all('#https://intake\.guycolle\.services/outlook-addin/(icon-\d+\.png)#', File::get($this->manifestPath), $matches);

    expect($matches[1])->not->toBeEmpty();

    foreach (array_unique($matches[1]) as $file) {
        expect(public_path("outlook-addin/{$file}"))->toBeFile();
    }
});

it('keeps the add-in id across runs', function () {
    $this->artisan('intake:addin-manifest', ['--output' => $this->manifestPath])->assertSuccessful();
    $first = (string) manifestXml($this->manifestPath)->Id;

    $this->artisan('intake:addin-manifest', ['--output' => $this->manifestPath])->assertSuccessful();

    expect((string) manifestXml($this->manifestPath)->Id)->toBe($first);
});

it('refuses an APP_URL without https', function () {
    config(['app.url' => 'http://intake.guycolle.services']);

    $this->artisan('intake:addin-manifest', ['--output' => $this->manifestPath])->assertFailed();

    expect(File::exists($this->manifestPath))->toBeFalse();
});

it('uses the official VersionOverrides namespaces, otherwise Outlook ignores the button', function () {
    $this->artisan('intake:addin-manifest', ['--output' => $this->manifestPath])->assertSuccessful();

    $dom = new DOMDocument;
    $dom->load($this->manifestPath);
    $outer = $dom->documentElement->getElementsByTagName('VersionOverrides')->item(0);
    $inner = $outer->getElementsByTagName('VersionOverrides')->item(0);

    expect($outer->namespaceURI)->toBe('http://schemas.microsoft.com/office/mailappversionoverrides/1.0')
        ->and($outer->getAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'type'))->toBe('VersionOverridesV1_0')
        ->and($inner->namespaceURI)->toBe('http://schemas.microsoft.com/office/mailappversionoverrides/1.1')
        ->and($inner->getAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'type'))->toBe('VersionOverridesV1_1');
});
