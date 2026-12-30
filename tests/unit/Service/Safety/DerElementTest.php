<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Safety;

use OCA\Versioniq\Service\Safety\DerElement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * Reading DER elements: short and long lengths, children, a tagged child,
 * integers as hex, and every way the bytes can fail to be a whole element.
 *
 * @spec openspec/changes/archive/2026-11-20-safety-withdrawn-and-revoked/specs/withdrawn-and-revoked/spec.md#requirement-installed-apps-are-rechecked-against-a-current-revocation-list
 */
#[CoversClass(\OCA\Versioniq\Service\Safety\DerElement::class)]
final class DerElementTest extends TestCase {
	public function testASequenceIsWalkedIntoItsChildren(): void {
		// SEQUENCE { INTEGER 0x00 0x1F, OCTET STRING "ab" }
		$der = "\x30\x08\x02\x02\x00\x1F\x04\x02ab";

		$sequence = DerElement::at($der);

		$this->assertSame(DerElement::TAG_SEQUENCE, $sequence->tag);
		$this->assertSame(2, $sequence->contentOffset);
		$this->assertSame(10, $sequence->end);
		$this->assertSame($der, $sequence->encoded());
		$children = $sequence->children();
		$this->assertSame([DerElement::TAG_INTEGER, DerElement::TAG_OCTET_STRING], array_map(static fn (DerElement $e): int => $e->tag, $children));
		$this->assertSame('1F', $sequence->child(0, DerElement::TAG_INTEGER)->integerHex());
		$this->assertSame('ab', $sequence->child(1, DerElement::TAG_OCTET_STRING)->content());
		$this->assertSame("\x04\x02ab", $children[1]->encoded());
	}

	public function testALongFormLengthIsRead(): void {
		$content = str_repeat('x', 200);
		$element = DerElement::at("\x04\x81\xC8" . $content);

		$this->assertSame(3, $element->contentOffset);
		$this->assertSame($content, $element->content());
	}

	public function testAnElementIsReadAtAnOffset(): void {
		$element = DerElement::at("\x05\x00\x02\x01\x00", 2);

		$this->assertSame(2, $element->offset);
		$this->assertSame('0', $element->integerHex());
	}

	public function testAChildWithAnotherTagOrMissingIsRefused(): void {
		$sequence = DerElement::at("\x30\x03\x02\x01\x07");

		try {
			$sequence->child(0, DerElement::TAG_OID);
			$this->fail('A child with another tag was accepted');
		} catch (UnexpectedValueException $error) {
			$this->assertSame('Expected DER tag 0x06 at position 0.', $error->getMessage());
		}

		$this->expectExceptionMessage('Expected DER tag 0x02 at position 1.');
		$sequence->child(1, DerElement::TAG_INTEGER);
	}

	public function testNormalHexIsUpperCaseWithoutLeadingZeros(): void {
		$this->assertSame('ABC', DerElement::normalHex('000abc'));
		$this->assertSame('0', DerElement::normalHex('0000'));
	}

	public function testFewerThanTwoBytesAreATruncatedElement(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('Truncated DER element.');

		DerElement::at("\x30");
	}

	public function testALengthOfMoreThanFourBytesIsUnsupported(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('Unsupported DER length.');

		DerElement::at("\x04\x85\x00\x00\x00\x00\x01x");
	}

	public function testLengthBytesPastTheEndAreUnsupported(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('Unsupported DER length.');

		DerElement::at("\x04\x82\x01");
	}

	public function testContentPastTheEndIsTruncated(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('Truncated DER content.');

		DerElement::at("\x04\x05abc");
	}

	public function testAChildRunningPastItsParentIsRefused(): void {
		// The SEQUENCE claims two bytes, its child three.
		$sequence = DerElement::at("\x30\x02\x04\x03abc");

		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('DER element runs past its parent.');

		$sequence->children();
	}
}
