<?php

namespace App\Http\Controllers;

use App\Services\ImageSearch\ImageSearch;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/** البحث بالصورة في الموقع: صفحة رفع الصورة، ونتائج المنتجات التي تشبهها. */
class ImageSearchController extends Controller
{
    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return ['image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240']];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'image.required' => 'اختار صورة القطعة اللي بدك تدوّر عليها.',
            'image.image' => 'الملف المرفوع ليس صورة صالحة.',
            'image.mimes' => 'الصورة لازم تكون JPG أو PNG أو WEBP.',
            'image.max' => 'الصورة كبيرة كتير، الحد 10 ميغابايت.',
        ];
    }

    public function show(ImageSearch $search)
    {
        abort_unless($search->enabled(), 404);

        return view('search.image', ['products' => null, 'preview' => null, 'error' => null]);
    }

    public function search(Request $request, ImageSearch $search)
    {
        abort_unless($search->enabled(), 404);
        $photo = $request->validate(self::rules(), self::messages())['image'];

        try {
            $products = $search->similarTo($photo->getRealPath());
            $error = null;
        } catch (DomainException $e) {
            $products = null;
            $error = $e->getMessage();
        }

        return view('search.image', ['products' => $products, 'preview' => $this->preview($photo), 'error' => $error]);
    }

    /** نسخة صغيرة من صورة الزبون تظهر فوق النتائج، داخل الصفحة نفسها ولا تُحفظ. */
    private function preview(UploadedFile $photo): ?string
    {
        $image = @imagecreatefromstring((string) file_get_contents($photo->getRealPath()));
        if ($image === false) {
            return null;
        }
        $small = imagescale($image, 240);
        ob_start();
        imagejpeg($small ?: $image, null, 75);

        return 'data:image/jpeg;base64,'.base64_encode((string) ob_get_clean());
    }
}
