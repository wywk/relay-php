<?php

declare(strict_types=1);

namespace Relay\DTO;

use Relay\Exceptions\RelayException;

/**
 * A single image content part for multimodal chat messages.
 *
 * Relay stays dependency-free: media type is inferred from the file
 * extension (or supplied explicitly), never from a magic-number/imagick
 * extension. The same part is rendered into each provider's native shape:
 * OpenAI image_url, Anthropic image source.
 *
 * Typical use:
 *   ImagePart::fromPath('/tmp/chart.png')
 *   ImagePart::fromBase64($b64, 'image/png')
 *   ImagePart::fromUrl('https://example.com/a.jpg')
 *   ImagePart::fromDataUri('data:image/png;base64,iVBOR...')
 */
final class ImagePart
{
    /** @var string 'base64' or 'url' */
    private string $kind;

    /** @var string base64 payload (no data: prefix) or a remote URL */
    private string $data;

    /** @var string e.g. image/png */
    private string $mediaType;

    private function __construct(string $kind, string $data, string $mediaType)
    {
        $this->kind = $kind;
        $this->data = $data;
        $this->mediaType = $mediaType;
    }

    /**
     * Read a local file and encode it as base64. Media type is inferred from
     * the extension unless explicitly supplied.
     */
    public static function fromPath(string $path, ?string $mediaType = null): self
    {
        if ($path === '' || ! is_file($path) || ! is_readable($path)) {
            throw new RelayException(sprintf('ImagePart: file not readable: %s', $path));
        }
        $bytes = file_get_contents($path);
        if ($bytes === false || $bytes === '') {
            throw new RelayException(sprintf('ImagePart: failed to read file: %s', $path));
        }

        return new self('base64', base64_encode($bytes), $mediaType ?? self::guessMediaType($path));
    }

    /**
     * Raw base64 bytes (data: prefix is added when rendering for providers).
     */
    public static function fromBase64(string $base64, string $mediaType): self
    {
        if ($base64 === '' || $mediaType === '') {
            throw new RelayException('ImagePart: fromBase64 requires data and a media type.');
        }

        return new self('base64', $base64, $mediaType);
    }

    /**
     * A remote image URL. Providers that fetch it themselves receive the URL
     * as-is; no HTTP call is made by Relay.
     */
    public static function fromUrl(string $url): self
    {
        if (! preg_match('#^https?://#i', $url)) {
            throw new RelayException('ImagePart: fromUrl requires an http(s) URL.');
        }

        return new self('url', $url, '');
    }

    /**
     * Parse a full data URI (data:<type>;base64,<data>).
     */
    public static function fromDataUri(string $uri): self
    {
        if (preg_match('#^data:([^;,]+);base64,(.+)$#s', $uri, $m) !== 1) {
            throw new RelayException('ImagePart: invalid base64 data URI.');
        }

        return new self('base64', $m[2], $m[1]);
    }

    /**
     * Lossless storage shape used by Message::toStorageArray() for session
     * persistence. Provider-facing shapes (toOpenAIArray / toAnthropicArray)
     * are not invertible — a base64 data URI cannot be told apart from a URL
     * without parsing — so storage keeps kind / data / media type verbatim.
     *
     * @return array{kind: string, data: string, media_type: string}
     */
    public function toStorageArray(): array
    {
        return [
            'kind' => $this->kind,
            'data' => $this->data,
            'media_type' => $this->mediaType,
        ];
    }

    /**
     * @param array<string, mixed> $data output of {@see toStorageArray()}
     */
    public static function fromStorageArray(array $data): self
    {
        $kind = isset($data['kind']) && is_string($data['kind']) ? $data['kind'] : '';
        $dataValue = isset($data['data']) && is_string($data['data']) ? $data['data'] : '';
        $mediaType = isset($data['media_type']) && is_string($data['media_type']) ? $data['media_type'] : '';

        if (($kind !== 'base64' && $kind !== 'url') || $dataValue === '' || ($kind === 'base64' && $mediaType === '')) {
            throw new RelayException('ImagePart::fromStorageArray(): invalid payload.');
        }

        return new self($kind, $dataValue, $mediaType);
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function mediaType(): string
    {
        return $this->mediaType;
    }

    /**
     * OpenAI-compatible image_url object.
     *
     * @return array<string, mixed>
     */
    public function toOpenAIArray(): array
    {
        $url = $this->kind === 'url'
            ? $this->data
            : sprintf('data:%s;base64,%s', $this->mediaType, $this->data);

        return ['type' => 'image_url', 'image_url' => ['url' => $url]];
    }

    /**
     * Anthropic image block, with base64 or url source.
     *
     * @return array<string, mixed>
     */
    public function toAnthropicArray(): array
    {
        $source = $this->kind === 'url'
            ? ['type' => 'url', 'url' => $this->data]
            : ['type' => 'base64', 'media_type' => $this->mediaType, 'data' => $this->data];

        return ['type' => 'image', 'source' => $source];
    }

    /**
     * Infer media type from a path or URL extension. No fileinfo/mbstring needed.
     */
    private static function guessMediaType(string $path): string
    {
        $ext = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
        $map = [
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'bmp' => 'image/bmp',
        ];

        if (! isset($map[$ext])) {
            throw new RelayException(sprintf(
                'ImagePart: cannot infer media type for ".%s"; pass it explicitly.',
                $ext
            ));
        }

        return $map[$ext];
    }
}
