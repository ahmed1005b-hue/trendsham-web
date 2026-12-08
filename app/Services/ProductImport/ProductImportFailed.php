<?php

namespace App\Services\ProductImport;

use RuntimeException;

/** أخطاء صفوف ملف المنتجات؛ لا يُضاف أي منتج عند وجودها. */
class ProductImportFailed extends RuntimeException
{
    /** أكثر عدد أخطاء نعرضه، حتى لا تطول الصفحة بملف كله خطأ. */
    public const SHOWN = 30;

    /** @param  list<string>  $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('ما أضفنا ولا منتج، لأن في أخطاء بالملف. صلّحها وارفع الملف مرة تانية:');
    }

    /** @return list<string> */
    public function shownErrors(): array
    {
        $shown = array_slice($this->errors, 0, self::SHOWN);
        if (count($this->errors) > self::SHOWN) {
            $shown[] = __('و:count أخطاء تانية.', ['count' => count($this->errors) - self::SHOWN]);
        }

        return $shown;
    }
}
