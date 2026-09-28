<?php

declare(strict_types=1);

namespace App\Domains\It\Models;

use App\Domains\It\Models\Concerns\HasLocalizedFields;
use App\Domains\It\Models\Concerns\PublishesContent;

/** FAQ item (content/faq.yaml), keyed by `key`. */
class Faq extends ItModel
{
    use HasLocalizedFields;
    use PublishesContent;

    protected $table = 'faqs';

    /** @var list<string> */
    protected array $localized = ['question', 'answer'];

    protected $fillable = ['key', 'category', 'question', 'answer', 'sort', 'status'];

    protected $casts = ['sort' => 'integer'];

    /** @return list<string> */
    public function revalidationTags(): array
    {
        return ['faq', 'page:faq'];
    }
}
