<?php

namespace App\Services\ImageSearch;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * بصمات CLIP على السيرفر نفسه عبر السكربت embed_image.py (numpy وPillow وonnxruntime).
 *
 * تحميل بايثون والنموذج يأخذ ثوانٍ في كل مرة، فيبقى "مساعد" دائم يحمل النموذج مرة واحدة
 * ويستمع على 127.0.0.1 فقط (بحث الزبون ~ ثانية). إذا لم يكن شغّالاً يُشغَّل في الخلفية،
 * وهذا الطلب يُخدم بالطريقة العادية. المساعد يطفئ نفسه بعد 30 دقيقة بلا طلبات.
 */
class LocalImageEmbedder implements ImageEmbedder
{
    public function __construct(
        private ?string $python,
        private ?string $modelPath,
        private int $timeoutSeconds,
        private int $workerPort = 0,
    ) {}

    public function available(): bool
    {
        return $this->python !== null && $this->python !== '' && is_file($this->python)
            && $this->modelPath !== null && $this->modelPath !== '' && is_file($this->modelPath);
    }

    public function embed(array $imagePaths): array
    {
        if ($imagePaths === []) {
            return [];
        }
        if (! $this->available()) {
            throw new RuntimeException('The image search model is not installed.');
        }

        $lines = $this->fromWorker($imagePaths) ?? $this->fromProcess($imagePaths);

        return array_map(fn (string $line) => str_starts_with($line, 'ERROR') ? null : ImageVectors::decode($line), $lines);
    }

    /** @return list<string>|null سطر لكل صورة، أو null إذا لم يكن المساعد متاحاً */
    private function fromWorker(array $imagePaths): ?array
    {
        if ($this->workerPort <= 0) {
            return null;
        }

        try {
            $response = Http::connectTimeout(1)->timeout($this->timeoutSeconds)
                ->withBody(implode("\n", $imagePaths), 'text/plain')
                ->post("http://127.0.0.1:{$this->workerPort}/embed");
        } catch (ConnectionException) {
            $this->startWorker();

            return null;
        }

        $lines = preg_split('/\R/', trim($response->body())) ?: [];

        return $response->successful() && count($lines) === count($imagePaths) ? $lines : null;
    }

    /** @return list<string> */
    private function fromProcess(array $imagePaths): array
    {
        // المسارات على المدخل سطراً سطراً: قائمة طويلة تتجاوز حد طول الأمر في ويندوز
        $result = Process::timeout($this->timeoutSeconds)
            ->input(implode("\n", $imagePaths)."\n")
            ->run([$this->python, '-I', __DIR__.'/embed_image.py', $this->modelPath]);

        $lines = preg_split('/\R/', trim($result->output())) ?: [];
        if (! $result->successful() || count($lines) !== count($imagePaths)) {
            throw new RuntimeException('Image embedding failed: '.mb_substr($result->errorOutput(), 0, 500));
        }

        return $lines;
    }

    /** يشغّل المساعد في الخلفية مرة واحدة (لا يُعاد التشغيل أثناء تحميل النموذج). */
    private function startWorker(): void
    {
        if (! Cache::add('image-search-worker-starting', true, 120)) {
            return;
        }

        $arguments = array_map('escapeshellarg', [
            $this->python, '-I', __DIR__.'/embed_image.py', $this->modelPath, '--serve', (string) $this->workerPort,
        ]);

        if (PHP_OS_FAMILY === 'Windows') {
            pclose(popen('start "" /B '.implode(' ', $arguments).' > NUL 2>&1', 'r'));
        } else {
            exec('nohup '.implode(' ', $arguments).' > /dev/null 2>&1 &');
        }
    }
}
