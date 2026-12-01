<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class CommercialImageFingerprint
{
    /** dHash RGB 9x8, row-major, left luminance > right; 8x8 RGB signature.
     * @return array{sha256: string, perceptual_hash: string, visual_signature: string, mime_type: string, width: int, height: int, bytes: int} */
    public function inspect(UploadedFile $file): array
    {
        $bytes = $file->getContent();
        $size = @getimagesizefromstring($bytes);
        if (! $size || ! in_array($size['mime'], ['image/jpeg', 'image/png', 'image/webp'], true) || $size[0] * $size[1] > 16777216) {
            throw ValidationException::withMessages(['image' => 'Se requiere una imagen JPEG, PNG o WebP de hasta 16 megapixeles.']);
        }
        $source = @imagecreatefromstring($bytes);
        if (! $source) {
            throw ValidationException::withMessages(['image' => 'La imagen no se puede decodificar.']);
        }
        try {
            $small = imagecreatetruecolor(9, 8);
            imagecopyresampled($small, $source, 0, 0, 0, 0, 9, 8, $size[0], $size[1]);
            $hash = '';
            for ($y = 0; $y < 8; $y++) {
                $row = 0;
                for ($x = 0; $x < 8; $x++) {
                    $row = ($row << 1) | (int) ($this->luminance($this->color($small, $x, $y)) > $this->luminance($this->color($small, $x + 1, $y)));
                }
                $hash .= sprintf('%02x', $row);
            }
            imagedestroy($small);
            $small = imagecreatetruecolor(8, 8);
            imagecopyresampled($small, $source, 0, 0, 0, 0, 8, 8, $size[0], $size[1]);
            $signature = '';
            for ($y = 0; $y < 8; $y++) {
                for ($x = 0; $x < 8; $x++) {
                    $rgb = $this->color($small, $x, $y);
                    $signature .= chr(($rgb >> 16) & 255).chr(($rgb >> 8) & 255).chr($rgb & 255);
                }
            }
            imagedestroy($small);
        } finally {
            imagedestroy($source);
        }

        return ['sha256' => hash('sha256', $bytes), 'perceptual_hash' => $hash, 'visual_signature' => base64_encode($signature),
            'mime_type' => $size['mime'], 'width' => $size[0], 'height' => $size[1], 'bytes' => strlen($bytes)];
    }

    public function similar(string $leftHash, string $leftSignature, string $rightHash, string $rightSignature): bool
    {
        $distance = 0;
        for ($i = 0; $i < 16; $i++) {
            $distance += substr_count(decbin(hexdec($leftHash[$i]) ^ hexdec($rightHash[$i])), '1');
        }
        if ($distance > config('commercial.images.max_hash_distance')) {
            return false;
        }
        $left = base64_decode($leftSignature, true);
        $right = base64_decode($rightSignature, true);
        if ($left === false || $right === false || strlen($left) !== 192 || strlen($right) !== 192) {
            return false;
        }
        $error = 0;
        for ($i = 0; $i < 192; $i++) {
            $error += abs(ord($left[$i]) - ord($right[$i]));
        }

        return $error / 192 <= config('commercial.images.max_color_error');
    }

    private function color(\GdImage $image, int $x, int $y): int
    {
        $color = imagecolorat($image, $x, $y);
        if ($color === false) {
            throw new \RuntimeException('IMAGE_FINGERPRINT_FAILED');
        }

        return $color;
    }

    private function luminance(int $rgb): int
    {
        return 299 * (($rgb >> 16) & 255) + 587 * (($rgb >> 8) & 255) + 114 * ($rgb & 255);
    }
}
