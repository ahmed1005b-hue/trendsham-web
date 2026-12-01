<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CategoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        if (! $this->resource) {
            return [];
        }

        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'translated_name' => $this->translatedName(request()->getPreferredLanguage() ?? app()->getLocale()),
            'name_en' => $this->translatedName('en'),
            'name_tr' => $this->translatedName('tr'),
            'image' => $this->image ? asset('storage/'.$this->image) : null,
            'children' => CategoryResource::collection($this->whenLoaded('children')),
        ];
    }
}
