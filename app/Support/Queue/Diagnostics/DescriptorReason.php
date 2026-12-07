<?php

declare(strict_types=1);

namespace App\Support\Queue\Diagnostics;

/**
 * R2-2 (68m4 §2.2) — the closed enum of `omitted:` reasons. A reason states that
 * a property was present ("a quoted literal existed"), never its content.
 */
final class DescriptorReason
{
    public const NOT_ALLOWLISTED = 'NOT_ALLOWLISTED';

    public const QUOTED_LITERAL = 'QUOTED_LITERAL';

    public const NUMERIC_LITERAL = 'NUMERIC_LITERAL';

    public const COMMENT = 'COMMENT';

    public const DOLLAR_QUOTE = 'DOLLAR_QUOTE';

    public const NON_ASCII = 'NON_ASCII';

    public const TOO_LONG = 'TOO_LONG';

    public const UNKNOWN_IDENTIFIER = 'UNKNOWN_IDENTIFIER';

    public const UNKNOWN_KEYWORD = 'UNKNOWN_KEYWORD';

    public const LEX_ERROR = 'LEX_ERROR';

    public const TEMPLATE_MISMATCH = 'TEMPLATE_MISMATCH';

    public const OUTSIDE_REPO = 'OUTSIDE_REPO';

    public const INVALID = 'INVALID';

    public const ALL = [
        self::NOT_ALLOWLISTED, self::QUOTED_LITERAL, self::NUMERIC_LITERAL, self::COMMENT, self::DOLLAR_QUOTE,
        self::NON_ASCII, self::TOO_LONG, self::UNKNOWN_IDENTIFIER, self::UNKNOWN_KEYWORD, self::LEX_ERROR,
        self::TEMPLATE_MISMATCH, self::OUTSIDE_REPO, self::INVALID,
    ];
}
