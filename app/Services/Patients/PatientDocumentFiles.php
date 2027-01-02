<?php

namespace App\Services\Patients;

use App\Models\Patients\PatientDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class PatientDocumentFiles
{
    private const DISK = 'patient-documents';

    /** @return array{original_name:string, mime_type:string, size_bytes:int, sha256_hex:string} */
    public function store(UploadedFile $file, string $type, string $key): array
    {
        try {
            $name = $file->getClientOriginalName();
            if (! $file->isValid() || $file->getSize() > 10485760 || ! $file->getSize()
                || mb_strlen($name) > 180 || ! preg_match('/\A[^\/\\\\\p{Cc}\p{Cf}]+\z/u', $name)) {
                $this->invalid();
            }
            $bytes = $file->get();
            if ($bytes === false || $bytes === '' || strlen($bytes) > 10485760) {
                $this->invalid();
            }
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (! isset(PatientDocument::EXTENSIONS[$mime])
                || PatientDocument::EXTENSIONS[$mime] !== ($extension === 'jpeg' ? 'jpg' : $extension)) {
                $this->invalid();
            }
            if ($mime === 'application/pdf') {
                if (in_array($type, ['radiograph', 'clinical_photo'], true)
                    || ! preg_match('/\A%PDF-\d\.\d/', $bytes)
                    || ! preg_match('/startxref\s+(\d+)\s+%%EOF\s*\z/', substr($bytes, -2048), $match)
                    || (int) $match[1] >= strlen($bytes)
                    || ! preg_match('/\A(?:xref\b|\d+\s+\d+\s+obj\b)/', substr($bytes, (int) $match[1], 64))) {
                    $this->invalid();
                }
            } else {
                $info = @getimagesizefromstring($bytes);
                if (! $info || $info['mime'] !== $mime || $info[0] * $info[1] > 25000000 || ! @imagecreatefromstring($bytes)) {
                    $this->invalid();
                }
            }
            if (! Storage::disk(self::DISK)->put($key, Crypt::encryptString($bytes))) {
                throw new RuntimeException;
            }

            return ['original_name' => $name, 'mime_type' => $mime, 'size_bytes' => strlen($bytes), 'sha256_hex' => hash('sha256', $bytes)];
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable) {
            abort(503);
        }
    }

    public function read(PatientDocument $document): string
    {
        try {
            $bytes = Crypt::decryptString(Storage::disk(self::DISK)->get($document->storage_key));
            if (strlen($bytes) !== $document->size_bytes || ! hash_equals($document->sha256_hex, hash('sha256', $bytes))) {
                throw new RuntimeException;
            }

            return $bytes;
        } catch (Throwable) {
            abort(503);
        }
    }

    public function discard(string $key): void
    {
        try {
            if (! Storage::disk(self::DISK)->delete($key)) {
                throw new RuntimeException;
            }
        } catch (Throwable) {
            throw new RuntimeException('Clinical document cleanup failed.');
        }
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['file' => __('Choose a valid PDF, JPEG or PNG up to 10 MiB.')]);
    }
}
