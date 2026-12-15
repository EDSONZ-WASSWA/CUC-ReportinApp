<?php

use App\Models\Form;

/** The seeded database publishes every definition in database/forms/. */
test('the form seeder publishes all form definitions', function () {
    $files = glob(database_path('forms/*.json'));
    expect($files)->toHaveCount(13);

    foreach ($files as $file) {
        $key = basename($file, '.json');
        $form = Form::withoutGlobalScope('conference')->where('key', $key)->first();
        expect($form, "form '{$key}' was not published")->not->toBeNull()
            ->and($form->status)->toBe('published')
            ->and($form->current_version_id)->not->toBeNull();
    }
});
