<?php

namespace Tests\Feature;

use App\Services\ImageSearch\ImageVectors;
use App\Services\ImageSearch\LocalImageEmbedder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/** محرك البصمات: يسأل المساعد الدائم أولاً، وإذا لم يكن شغّالاً يشغّل السكربت مرة واحدة. */
class LocalImageEmbedderTest extends TestCase
{
    private string $python;

    private string $model;

    protected function setUp(): void
    {
        parent::setUp();
        $this->python = tempnam(sys_get_temp_dir(), 'py');
        $this->model = tempnam(sys_get_temp_dir(), 'onnx');
    }

    protected function tearDown(): void
    {
        @unlink($this->python);
        @unlink($this->model);
        parent::tearDown();
    }

    private function embedder(int $port): LocalImageEmbedder
    {
        return new LocalImageEmbedder($this->python, $this->model, 30, $port);
    }

    public function test_the_running_worker_answers_without_starting_python(): void
    {
        Process::fake();
        Http::fake(['127.0.0.1:8765/embed' => Http::response(ImageVectors::encode([1.0, 0.0])."\nERROR broken file")]);

        $vectors = $this->embedder(8765)->embed(['a.jpg', 'b.jpg']);

        $this->assertEqualsWithDelta([1.0, 0.0], $vectors[0], 0.0001);
        $this->assertNull($vectors[1]);
        Process::assertNothingRan();
        Http::assertSent(fn ($request) => $request->body() === "a.jpg\nb.jpg");
    }

    public function test_without_the_worker_the_script_runs_once(): void
    {
        Cache::put('image-search-worker-starting', true, 60); // لا يُشغَّل مساعد حقيقي أثناء الاختبار
        Http::fake(['*' => Http::failedConnection()]);
        Process::fake(['*' => Process::result(ImageVectors::encode([0.0, 1.0]))]);

        $vectors = $this->embedder(8765)->embed(['a.jpg']);

        $this->assertEqualsWithDelta([0.0, 1.0], $vectors[0], 0.0001);
        Process::assertRan(fn ($process) => $process->input === "a.jpg\n");
    }

    public function test_port_zero_skips_the_worker(): void
    {
        Http::fake();
        Process::fake(['*' => Process::result(ImageVectors::encode([1.0]))]);

        $this->embedder(0)->embed(['a.jpg']);

        Http::assertNothingSent();
        Process::assertRanTimes(fn () => true, 1);
    }
}
