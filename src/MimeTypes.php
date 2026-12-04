<?php

declare(strict_types=1);

namespace Glue;

/**
 * MIME Type mapping table as defined in GLUE Specification v1.0 (Section 8).
 *
 * Maps numeric codes (uint16) to standard MIME type strings.
 * Applications can extend this table with custom codes (0x0100-0xFFFF).
 */
class MimeTypes
{
    // Generic / Unknown
    public const OCTET_STREAM = 0x0000;

    // Images
    public const IMAGE_JPEG = 0x0001;
    public const IMAGE_PNG  = 0x0002;
    public const IMAGE_WEBP = 0x0003;
    public const IMAGE_GIF  = 0x0004;

    // Documents
    public const APPLICATION_PDF  = 0x0010;
    public const APPLICATION_DOC  = 0x0011;
    public const APPLICATION_DOCX = 0x0012;

    // Video
    public const VIDEO_MP4 = 0x0020;
    public const VIDEO_MOV = 0x0021;

    // Audio
    public const AUDIO_MPEG = 0x0030;

    // Archives
    public const APPLICATION_ZIP = 0x0040;

    // Text
    public const TEXT_PLAIN = 0x00FF;

    /**
     * @var array<int, string> Internal mapping from code to MIME string
     */
    private static array $codeToMime = [
        self::OCTET_STREAM     => 'application/octet-stream',
        self::IMAGE_JPEG       => 'image/jpeg',
        self::IMAGE_PNG        => 'image/png',
        self::IMAGE_WEBP       => 'image/webp',
        self::IMAGE_GIF        => 'image/gif',
        self::APPLICATION_PDF  => 'application/pdf',
        self::APPLICATION_DOC  => 'application/msword',
        self::APPLICATION_DOCX => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        self::VIDEO_MP4        => 'video/mp4',
        self::VIDEO_MOV        => 'video/quicktime',
        self::AUDIO_MPEG       => 'audio/mpeg',
        self::APPLICATION_ZIP  => 'application/zip',
        self::TEXT_PLAIN       => 'text/plain',
    ];

    /**
     * @var array<string, int> Reverse mapping from MIME string to code
     */
    private static array $mimeToCode = [];

    /**
     * @var array<int, string> User-defined custom mappings (0x0100-0xFFFF)
     */
    private static array $customMappings = [];

    /**
     * Returns the MIME type string for a given numeric code.
     *
     * @param int $code Numeric code (uint16)
     * @return string MIME type string
     */
    public static function getMimeType(int $code): string
    {
        if (isset(self::$codeToMime[$code])) {
            return self::$codeToMime[$code];
        }

        if (isset(self::$customMappings[$code])) {
            return self::$customMappings[$code];
        }

        return self::$codeToMime[self::OCTET_STREAM];
    }

    /**
     * Returns the numeric code for a given MIME type string.
     *
     * @param string $mime MIME type string (e.g., 'image/jpeg')
     * @return int Numeric code (uint16)
     */
    public static function getCode(string $mime): int
    {
        self::buildReverseMap();

        $mime = strtolower(trim($mime));

        if ($mime !== '' && isset(self::$mimeToCode[$mime])) {
            return self::$mimeToCode[$mime];
        }

        return self::OCTET_STREAM;
    }

    /**
     * Registers a custom MIME type mapping.
     * Codes must be in range 0x0100-0xFFFF (reserved for applications).
     *
     * @param int $code Custom code (0x0100-0xFFFF)
     * @param string $mime MIME type string
     * @throws \InvalidArgumentException If code is out of range or MIME is empty
     */
    public static function register(int $code, string $mime): void
    {
        if ($code < 0x0100 || $code > 0xFFFF) {
            throw new \InvalidArgumentException(
                'Custom MIME codes must be in range 0x0100-0xFFFF. Got: 0x' . dechex($code)
            );
        }

        $normalized = strtolower(trim($mime));
        if ($normalized === '') {
            throw new \InvalidArgumentException('MIME type string cannot be empty.');
        }

        self::$customMappings[$code] = $normalized;
        self::$mimeToCode = []; // Force rebuild
    }

    /**
     * Attempts to detect MIME type from file content (magic bytes).
     *
     * @param string $data First bytes of the file (at least 12 bytes recommended)
     * @return int Numeric code
     */
    public static function detectFromContent(string $data): int
    {
        $len = strlen($data);
        if ($len < 4) {
            return self::OCTET_STREAM;
        }

        // JPEG: FF D8 FF
        if (str_starts_with($data, "\xFF\xD8\xFF")) {
            return self::IMAGE_JPEG;
        }

        // PNG: 89 50 4E 47
        if (str_starts_with($data, "\x89PNG")) {
            return self::IMAGE_PNG;
        }

        // GIF: 47 49 46 38 (GIF87a / GIF89a)
        if (str_starts_with($data, 'GIF8')) {
            return self::IMAGE_GIF;
        }

        // WebP: RIFF....WEBP
        if ($len >= 12 && str_starts_with($data, 'RIFF') && substr($data, 8, 4) === 'WEBP') {
            return self::IMAGE_WEBP;
        }

        // PDF: %PDF
        if (str_starts_with($data, '%PDF')) {
            return self::APPLICATION_PDF;
        }

        // ZIP / OOXML (DOCX is a ZIP container; deeper inspection requires zip archive check)
        if (str_starts_with($data, "PK\x03\x04")) {
            return self::APPLICATION_ZIP;
        }

        // MP3: ID3 tag or MPEG frame sync (FF FB / FF F3 / FF F2)
        if (str_starts_with($data, 'ID3') || ($len >= 2 && ord($data[0]) === 0xFF && (ord($data[1]) & 0xE0) === 0xE0)) {
            return self::AUDIO_MPEG;
        }

        // MP4 / MOV: bytes 4..7 == 'ftyp'
        if ($len >= 12 && substr($data, 4, 4) === 'ftyp') {
            $brand = substr($data, 8, 4);
            if ($brand === 'qt  ') {
                return self::VIDEO_MOV;
            }
            return self::VIDEO_MP4;
        }

        return self::OCTET_STREAM;
    }

    /**
     * Builds the reverse mapping (MIME string -> code) lazily.
     */
    private static function buildReverseMap(): void
    {
        if (!empty(self::$mimeToCode)) {
            return;
        }

        self::$mimeToCode = array_flip(self::$codeToMime);

        foreach (self::$customMappings as $code => $mime) {
            self::$mimeToCode[$mime] = $code;
        }
    }
}