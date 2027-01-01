<?php

declare(strict_types=1);

namespace Vaulter\Documents\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Vaulter\Documents\Data\Comments\AddCommentInput;
use Vaulter\Documents\Rules\CommentAnchorBounds;

final class CommentAnchorBoundsTest extends TestCase
{
    public function test_the_public_rule_accepts_null_and_the_exact_json_byte_limit(): void
    {
        self::assertNull(CommentAnchorBounds::error(null));
        self::assertNull(CommentAnchorBounds::error(['value' => str_repeat('a', 16372)]));
    }

    public function test_the_public_rule_reports_the_same_error_as_the_comment_input(): void
    {
        $anchor = ['value' => str_repeat('a', 16373)];
        $error = CommentAnchorBounds::error($anchor);
        self::assertNotNull($error);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($error);
        new AddCommentInput('message', anchor: $anchor);
    }
}
