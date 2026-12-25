<?php

declare(strict_types=1);

namespace Synth\Tests\WorldKnowledge;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Synth\Core\Entities\System\WorldKnowledgeLegacyReview;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeImporter;

final class WorldKnowledgeLegacyCapTest extends TestCase
{
    public function testMaxLegacyBytesConstantIsPublicAnd64MiB(): void
    {
        self::assertSame(67108864, WorldKnowledgeImporter::MAX_LEGACY_BYTES);
    }

    public function testRejectsCsvWhoseConvertedJsonRowsExceed64MiB(): void
    {
        // Input CSV is under 64 MiB (~65.3 MB < 67,108,864 bytes), but repeating all 9 JSON column keys per row
        // pushes the encoded JSON rows array past WorldKnowledgeImporter::MAX_LEGACY_BYTES (67,108,864 bytes).
        $header = "topic,topic_desc,knowledge_class,topic_desc_basic,knowledge_class_basic,aliases,tags,category,retrieval_phrases\n";
        $half = str_repeat('x', 1665);
        $row = "t,{$half},common,{$half},common,,,,\n";
        $csv = $header . str_repeat($row, 19500);

        self::assertLessThanOrEqual(WorldKnowledgeLegacyReview::MAX_DOCUMENT_BYTES, strlen($csv));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The converted rows are larger than 64 MiB. Split the file and convert each part. No data was written.');
        WorldKnowledgeLegacyReview::convert([
            'format' => 'csv',
            'document' => $csv,
        ]);
    }

    public function testPlainerValidationWordingWithoutLegacyPrefix(): void
    {
        try {
            WorldKnowledgeLegacyReview::convert([
                'format' => 'csv',
                'document' => "topic,topic_desc,knowledge_class,topic_desc_basic,knowledge_class_basic\n\"unclosed",
            ]);
            self::fail('Expected unclosed quote error.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('The CSV has an unclosed quoted field.', $error->getMessage());
        }

        try {
            WorldKnowledgeLegacyReview::convert([
                'format' => 'csv',
                'document' => "topic,only_one_col\nfoo,bar\n",
            ]);
            self::fail('Expected column header error.');
        } catch (InvalidArgumentException $error) {
            self::assertStringStartsWith('The CSV needs unique supported column names', $error->getMessage());
        }
    }
}
