<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/inc/autoload.php';

use GlpiPlugin\G4freports\Ses\Monthly\V1\Profile;

$reflection = new ReflectionClass(Profile::class);
$constant = $reflection->getReflectionConstant('FILES');
if ($constant === false) throw new RuntimeException('Missing frozen monthly file manifest.');
$files = $constant->getValue();
$dir = dirname(__DIR__) . '/src/Ses/Monthly/V1';
$failures = [];
foreach ($files as $name => $expected) {
    $path = $dir . '/' . $name;
    $actual = is_file($path) && !is_link($path) ? hash_file('sha256', $path) : null;
    if ($actual !== $expected) $failures[] = $name . ': ' . ($actual ?? 'arquivo ausente');
}
$template = dirname(__DIR__) . '/resources/monthly/v1/papel_timbrado_G4F.docx';
$actual = is_file($template) && !is_link($template) ? hash_file('sha256', $template) : null;
if ($actual !== Profile::TEMPLATE_SHA256) $failures[] = 'resources/monthly/v1/papel_timbrado_G4F.docx';
if ($failures) {
    fwrite(STDERR, "Integridade mensal V1: FALHOU\n" . implode("\n", $failures) . "\n");
    exit(1);
}
Profile::assertInstalled();
echo 'Integridade mensal V1: ' . (count($files) + 1) . " arquivos protegidos conferidos.\n";
