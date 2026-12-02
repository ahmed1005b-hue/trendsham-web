<?php

namespace App\Services\PhotoStudio;

use DomainException;
use GdImage;
use RuntimeException;

/**
 * يضع المنتج المقصوص (PNG شفاف) على خلفية مربعة: أبيض، أو مشهد استوديو
 * (جدار وأرضية بتدرّج ناعم + إضاءة خلف المنتج + ظل تحته).
 */
class SceneComposer
{
    /**
     * wall/floor: لون أعلى وأسفل كل جزء. null في floor = خلفية واحدة بلا أرضية.
     *
     * @var array<string, array{label: string, wall: array{0: string, 1: string}, floor: array{0: string, 1: string}|null, glow: int, shadow: int}>
     */
    public const SCENES = [
        'white' => ['label' => 'أبيض', 'wall' => ['#ffffff', '#ffffff'], 'floor' => null, 'glow' => 0, 'shadow' => 18],
        'studio' => ['label' => 'استوديو رمادي', 'wall' => ['#eceef1', '#f6f7f8'], 'floor' => ['#e4e6e9', '#d3d6da'], 'glow' => 40, 'shadow' => 34],
        'cream' => ['label' => 'بيج دافئ', 'wall' => ['#f3e9dc', '#faf4ec'], 'floor' => ['#eadbc7', '#dccab2'], 'glow' => 40, 'shadow' => 34],
        'pink' => ['label' => 'وردي ناعم', 'wall' => ['#f8e1e7', '#fdf1f4'], 'floor' => ['#f1d2da', '#e6bfca'], 'glow' => 40, 'shadow' => 30],
        'blue' => ['label' => 'أزرق سماوي', 'wall' => ['#dceaf6', '#eef5fb'], 'floor' => ['#cfe0ef', '#bcd2e6'], 'glow' => 40, 'shadow' => 30],
        'mint' => ['label' => 'أخضر نعناعي', 'wall' => ['#dcefe6', '#eef8f3'], 'floor' => ['#cde6da', '#b9dacb'], 'glow' => 40, 'shadow' => 30],
        'dark' => ['label' => 'أسود فاخر', 'wall' => ['#2b2e33', '#3b3f45'], 'floor' => ['#26292d', '#16181b'], 'glow' => 12, 'shadow' => 60],
    ];

    /** ارتفاع خط الأرضية من أعلى الصورة. */
    private const HORIZON = 0.66;

    /** أسفل المنتج يقف هنا. */
    private const BASELINE = 0.86;

    /**
     * @return string بايتات JPEG مربعة بالحجم المطلوب
     */
    public function compose(string $cutoutPng, string $scene, int $size, int $quality = 90): string
    {
        $config = self::SCENES[$scene] ?? throw new RuntimeException("Unknown scene [$scene].");

        $product = @imagecreatefromstring($cutoutPng);
        if (! $product) {
            throw new RuntimeException('The cutout is not a valid image.');
        }

        $box = $this->visibleBox($product);
        if ($box === null) {
            imagedestroy($product);
            throw new DomainException(__('لم نجد المنتج في الصورة. جرّب صورة أوضح.'));
        }
        [$left, $top, $width, $height] = $box;

        $canvas = imagecreatetruecolor($size, $size);
        $this->paintBackground($canvas, $config, $size);

        // المنتج يأخذ حتى 80% من العرض و72% من الارتفاع، ويقف على خط الأرضية.
        $scale = min(($size * 0.80) / $width, ($size * 0.72) / $height);
        $drawW = max(1, (int) round($width * $scale));
        $drawH = max(1, (int) round($height * $scale));
        $drawX = (int) round(($size - $drawW) / 2);
        $drawY = (int) round($size * self::BASELINE) - $drawH;

        $this->paintShadow($canvas, $size / 2, $drawY + $drawH, $drawW, $config['shadow']);

        imagealphablending($canvas, true);
        imagecopyresampled($canvas, $product, $drawX, $drawY, $left, $top, $drawW, $drawH, $width, $height);
        imagedestroy($product);

        ob_start();
        imagejpeg($canvas, null, $quality);
        $jpeg = (string) ob_get_clean();
        imagedestroy($canvas);

        return $jpeg;
    }

    /**
     * أصغر مستطيل يحوي البكسلات الظاهرة (غير الشفافة).
     *
     * @return array{0: int, 1: int, 2: int, 3: int}|null [left, top, width, height]
     */
    private function visibleBox(GdImage $image): ?array
    {
        $w = imagesx($image);
        $h = imagesy($image);

        // فحص على نسخة مصغّرة للسرعة، ثم تحويل الحدود للحجم الأصلي.
        $step = max(1, (int) floor(max($w, $h) / 400));
        $minX = $w;
        $minY = $h;
        $maxX = -1;
        $maxY = -1;

        for ($y = 0; $y < $h; $y += $step) {
            for ($x = 0; $x < $w; $x += $step) {
                $alpha = (imagecolorat($image, $x, $y) >> 24) & 0x7F;
                if ($alpha < 100) {
                    $minX = min($minX, $x);
                    $maxX = max($maxX, $x);
                    $minY = min($minY, $y);
                    $maxY = max($maxY, $y);
                }
            }
        }

        if ($maxX < 0) {
            return null;
        }

        $minX = max(0, $minX - $step);
        $minY = max(0, $minY - $step);
        $maxX = min($w - 1, $maxX + $step);
        $maxY = min($h - 1, $maxY + $step);

        return [$minX, $minY, $maxX - $minX + 1, $maxY - $minY + 1];
    }

    /** @param  array{wall: array{0: string, 1: string}, floor: array{0: string, 1: string}|null, glow: int}  $config */
    private function paintBackground(GdImage $canvas, array $config, int $size): void
    {
        imagealphablending($canvas, true);
        $horizon = $config['floor'] === null ? $size : (int) round($size * self::HORIZON);
        $blend = (int) round($size * 0.05);

        for ($y = 0; $y < $size; $y++) {
            if ($y < $horizon) {
                $rgb = $this->mix($config['wall'][0], $config['wall'][1], $horizon > 1 ? $y / ($horizon - 1) : 0);
            } else {
                $rgb = $this->mix($config['floor'][0], $config['floor'][1], ($y - $horizon) / max(1, $size - $horizon - 1));
            }

            // انتقال ناعم بين الجدار والأرضية بدل خط حاد.
            if ($config['floor'] !== null && abs($y - $horizon) < $blend) {
                $t = ($y - ($horizon - $blend)) / (2 * $blend);
                $rgb = $this->mixRgb($this->hex($config['wall'][1]), $this->hex($config['floor'][0]), $t);
            }

            imageline($canvas, 0, $y, $size - 1, $y, imagecolorallocate($canvas, ...$rgb));
        }

        // إضاءة بيضاء ناعمة خلف المنتج.
        if ($config['glow'] > 0) {
            $centerY = (int) round($size * 0.48);
            $steps = 24;
            for ($i = 0; $i < $steps; $i++) {
                $radius = (int) round($size * 0.62 * (1 - $i / $steps));
                $alpha = 127 - (int) round($config['glow'] / $steps * 1.6);
                imagefilledellipse($canvas, (int) ($size / 2), $centerY, $radius, (int) round($radius * 0.9), imagecolorallocatealpha($canvas, 255, 255, 255, max(0, $alpha)));
            }
        }
    }

    /** ظل بيضوي ناعم تحت المنتج: حلقات متداخلة شبه شفافة تغمق نحو المركز. */
    private function paintShadow(GdImage $canvas, float $centerX, int $baseY, int $productWidth, int $strength): void
    {
        $steps = 18;
        $width = $productWidth * 0.95;
        $height = max(6, $productWidth * 0.10);
        $alpha = 127 - max(1, (int) round($strength / $steps * 1.4));

        for ($i = 0; $i < $steps; $i++) {
            $factor = 1 - $i / $steps;
            imagefilledellipse($canvas, (int) $centerX, $baseY, (int) max(2, $width * $factor), (int) max(2, $height * $factor), imagecolorallocatealpha($canvas, 0, 0, 0, $alpha));
        }
    }

    /** @return array{0: int, 1: int, 2: int} */
    private function mix(string $from, string $to, float $t): array
    {
        return $this->mixRgb($this->hex($from), $this->hex($to), $t);
    }

    /**
     * @param  array{0: int, 1: int, 2: int}  $from
     * @param  array{0: int, 1: int, 2: int}  $to
     * @return array{0: int, 1: int, 2: int}
     */
    private function mixRgb(array $from, array $to, float $t): array
    {
        $t = max(0.0, min(1.0, $t));

        return [
            (int) round($from[0] + ($to[0] - $from[0]) * $t),
            (int) round($from[1] + ($to[1] - $from[1]) * $t),
            (int) round($from[2] + ($to[2] - $from[2]) * $t),
        ];
    }

    /** @return array{0: int, 1: int, 2: int} */
    private function hex(string $hex): array
    {
        return [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
    }
}
