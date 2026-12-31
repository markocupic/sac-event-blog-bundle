<?php

declare(strict_types=1);

/*
 * This file is part of SAC Event Blog Bundle.
 *
 * (c) Marko Cupic <m.cupic@gmx.ch>
 * @license GPL-3.0-or-later
 * For the full copyright and license information,
 * please view the LICENSE file that was distributed with this source code.
 * @link https://github.com/markocupic/sac-event-blog-bundle
 */

namespace Markocupic\SacEventBlogBundle\Util;

use Contao\Input;
use Contao\InputEncodingMode;
use Contao\StringUtil;

/**
 * Encodes and decodes the image meta data (caption, photographer) the
 * same way Contao does it for user input.
 */
final class ImageMetaEncoder
{
    /**
     * Returns the value as it has to be stored in tl_files.meta:
     * Insert tags are removed, special characters are encoded.
     */
    public function encode(mixed $value, int $maxLength): string
    {
        if (!\is_scalar($value)) {
            return '';
        }

        // Insert tags have no place in a caption: remove them
        $value = StringUtil::stripInsertTags((string) $value);

        // Limit the length of the text the member has entered, not the length of the encoded text
        $value = mb_substr(trim($value), 0, $maxLength);

        return Input::encodeInput($value, InputEncodingMode::encodeAll, true);
    }

    /**
     * Returns the stored value as plain text, e.g. for a form field.
     */
    public function decode(mixed $value): string
    {
        if (!\is_scalar($value)) {
            return '';
        }

        return StringUtil::revertInputEncoding((string) $value);
    }
}
