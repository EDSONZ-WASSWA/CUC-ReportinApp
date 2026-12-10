<?php

it('has no unlisted wording drift between form definitions and extracted sources', function () {
    $python = PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3';
    $found = trim((string) shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where python 2>NUL' : 'command -v python3 2>/dev/null || command -v python 2>/dev/null'));
    if ($found === '') {
        $this->markTestSkipped('python not on PATH');
    }

    $root = dirname(__DIR__, 3);
    $cwd = getcwd();
    chdir($root);
    exec(sprintf('%s tools/verify_forms.py 2>&1', $python), $output, $exitCode);
    chdir($cwd);

    expect($exitCode)->toBe(0, implode("\n", $output));
});
