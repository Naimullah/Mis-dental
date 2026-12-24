<?php

namespace App\Models\Documents;

use App\Enums\TemplateDocumentType;
use Database\Factories\Documents\DocumentTemplateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Table 118 print template. The clinic portal writes it through DocumentTemplates; branch settings select it.
 * Deactivated, never deleted.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int|null $branch_id
 * @property string $code
 * @property string $name
 * @property TemplateDocumentType $document_type
 * @property string $locale_code
 * @property string $title
 * @property string $paper_size
 * @property string|null $header_text
 * @property string|null $footer_text
 * @property bool $show_logo
 * @property int $version_no
 * @property string|null $numbering_system_code
 * @property bool $is_active
 */
class DocumentTemplate extends Model
{
    /** @use HasFactory<DocumentTemplateFactory> */
    use HasFactory;

    public const PAPER_SIZES = ['A4', 'A5', 'LETTER', 'THERMAL_80', 'THERMAL_58'];

    public const DIGIT_SYSTEMS = ['latn', 'arab', 'arabext'];

    /** A change to any of these is a new printed version. */
    public const PRINTED = ['document_type', 'locale_code', 'title', 'paper_size', 'header_text', 'footer_text', 'show_logo', 'numbering_system_code'];

    protected $fillable = self::PRINTED;

    protected static function newFactory(): DocumentTemplateFactory
    {
        return DocumentTemplateFactory::new();
    }

    protected function casts(): array
    {
        return ['document_type' => TemplateDocumentType::class, 'show_logo' => 'boolean', 'is_active' => 'boolean', 'version_no' => 'integer', 'branch_id' => 'integer'];
    }
}
