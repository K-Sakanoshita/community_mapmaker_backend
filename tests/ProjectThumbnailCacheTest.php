<?php
declare(strict_types=1);

use CommunityMapMaker\Activity\ThumbnailService;
require_once dirname(__DIR__) . '/lib/ThumbnailService.php';

$dir = sys_get_temp_dir() . '/cmm-project-thumb-' . bin2hex(random_bytes(6));
mkdir($dir);
try {
    $a = hash('sha256', 'project-a') . '-';
    $b = hash('sha256', 'project-b') . '-';
    foreach ([$a . 'one.img', $a . 'two.fail', $b . 'one.img', 'legacy.img'] as $name) file_put_contents($dir . '/' . $name, 'test');
    $service = new ThumbnailService(['cache_dir' => $dir]);
    if ($service->clearProject('project-a') !== 2) throw new RuntimeException('Expected two project cache entries removed');
    if (is_file($dir . '/' . $a . 'one.img') || is_file($dir . '/' . $a . 'two.fail')) throw new RuntimeException('Project cache remains');
    if (!is_file($dir . '/' . $b . 'one.img') || !is_file($dir . '/legacy.img')) throw new RuntimeException('Other project cache was removed');
    $version = file_get_contents($dir . '/' . $a . 'generation');
    if ($service->clearProject('project-a') !== 0 || file_get_contents($dir . '/' . $a . 'generation') === $version) throw new RuntimeException('Clear must invalidate in-progress generation even when empty');
    echo "Project thumbnail cache checks passed.\n";
} finally {
    foreach (glob($dir . '/*') ?: [] as $file) unlink($file);
    rmdir($dir);
}
