<?php

namespace App\Support\Assessment;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * A QR code drawn here, on the server, as an SVG data URI for an <img>: what it encodes is a
 * credential, so it never goes to an outside service.
 */
final class QrSvg
{
    public static function dataUri(string $content): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(240, 4), new SvgImageBackEnd));

        return 'data:image/svg+xml;base64,'.base64_encode(
            $writer->writeString($content, Encoder::DEFAULT_BYTE_MODE_ENCODING, ErrorCorrectionLevel::M()),
        );
    }
}
