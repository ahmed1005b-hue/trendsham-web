<?php

namespace App\Services\PhotoStudio;

use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * يشيل الخلفية على السيرفر نفسه (مجاناً) بنموذج ISNet المفتوح، عبر السكربت
 * remove_background.py. يحتاج بايثون مع numpy وPillow وonnxruntime، وملف النموذج.
 */
class LocalBackgroundRemover implements BackgroundRemover
{
    public function __construct(
        private ?string $python,
        private ?string $modelPath,
        private int $timeoutSeconds,
    ) {}

    public function available(): bool
    {
        return $this->python !== null && is_file($this->python)
            && $this->modelPath !== null && is_file($this->modelPath);
    }

    public function remove(string $imagePath): string
    {
        if (! $this->available()) {
            throw new RuntimeException('The background remover is not installed.');
        }

        $base = tempnam(sys_get_temp_dir(), 'cutout');
        $output = $base.'.png';

        try {
            $result = Process::timeout($this->timeoutSeconds)->run([
                $this->python, '-I', __DIR__.'/remove_background.py', $this->modelPath, $imagePath, $output,
            ]);

            if (! $result->successful() || ! is_file($output) || filesize($output) === 0) {
                throw new RuntimeException('Background removal failed: '.mb_substr($result->errorOutput(), 0, 500));
            }

            return (string) file_get_contents($output);
        } finally {
            @unlink($output);
            @unlink($base);
        }
    }
}
