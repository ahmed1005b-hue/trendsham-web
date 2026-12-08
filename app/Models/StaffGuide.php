<?php

namespace App\Models;

use Database\Factories\StaffGuideFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** صفحة من دليل الموظف: خطوات حالة متكررة، سطر لكل خطوة. */
class StaffGuide extends Model
{
    /** @use HasFactory<StaffGuideFactory> */
    use HasFactory;

    protected $fillable = ['title', 'section', 'steps', 'position', 'updated_by'];

    /** @return list<string> */
    public function stepList(): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/u', $this->steps) ?: [])));
    }
}
