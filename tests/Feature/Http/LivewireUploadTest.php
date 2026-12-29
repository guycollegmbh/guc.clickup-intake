<?php

use App\Filament\Resources\IntakeItems\Pages\TriageIntakeItem;
use App\Models\IntakeItem;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\MarkdownEditor;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\GenerateSignedUploadUrl;
use Livewire\Livewire;

/*
 * Livewire's upload route only checks its URL signature by default. config/livewire.php limits
 * it to users who may open the panel.
 */

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Storage::fake(FileUploadConfiguration::disk());
});

/**
 * Posts to a validly signed URL, the way Livewire's JavaScript does.
 */
function livewireUpload(): TestResponse
{
    return test()->post(
        (new GenerateSignedUploadUrl)->forLocal(),
        ['files' => [UploadedFile::fake()->createWithContent('shell.php', '<?php echo 1;')]],
        ['Accept' => 'application/json'],
    );
}

/**
 * Everything in the upload directory, including the .json file Livewire writes per upload.
 *
 * @return list<string>
 */
function livewireUploads(): array
{
    return FileUploadConfiguration::storage()->allFiles(FileUploadConfiguration::path());
}

it('refuses an upload by a guest even with a valid signature', function () {
    livewireUpload()->assertUnauthorized();

    expect(livewireUploads())->toBe([]);
});

it('refuses an upload by a deactivated user', function () {
    $this->actingAs(User::factory()->create(['active' => false]));

    livewireUpload()->assertForbidden();

    expect(livewireUploads())->toBe([]);
});

it('accepts an upload by a signed-in user', function () {
    $this->actingAs(User::factory()->create());

    livewireUpload()->assertOk();

    expect(livewireUploads())->toHaveCount(2);
});

it('offers no file attachments in the description editor of the triage page', function () {
    $item = IntakeItem::factory()->for(User::factory()->connected())->create();
    $this->actingAs($item->user);

    Livewire::test(TriageIntakeItem::class, ['record' => $item->getRouteKey()])
        ->assertFormFieldExists('description', 'form', fn (MarkdownEditor $field): bool => ! $field->hasFileAttachments()
            && ! $field->hasToolbarButton('attachFiles'));
});
