<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Unit;

use Drupal\commerce_customer_part_number\Csv\CsvCell;
use Drupal\commerce_customer_part_number\Csv\CsvEncoding;
use Drupal\commerce_customer_part_number\Csv\CsvReader;
use Drupal\commerce_customer_part_number\Csv\CsvWriter;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests CSV reading in chunks, writing, encodings and formula guards.
 *
 * Made-up test data words, for the spell checker:
 * cspell:ignore écrou Ärger Größe Żółw ДЕТАЛЬ
 * (that line lists them).
 */
#[CoversClass(CsvCell::class)]
#[CoversClass(CsvEncoding::class)]
#[CoversClass(CsvReader::class)]
#[CoversClass(CsvWriter::class)]
#[Group('commerce_customer_part_number')]
class CsvTest extends UnitTestCase {

  /**
   * Files created by the test.
   *
   * @var string[]
   */
  protected array $files = [];

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->files as $file) {
      @unlink($file);
    }
    parent::tearDown();
  }

  /**
   * Creates a temporary file.
   *
   * @param string $contents
   *   The contents.
   *
   * @return string
   *   The path.
   */
  protected function file(string $contents = ''): string {
    $path = tempnam(sys_get_temp_dir(), 'cpn');
    $this->assertIsString($path);
    file_put_contents($path, $contents);
    $this->files[] = $path;
    return $path;
  }

  /**
   * Provides cells and their escaped form.
   *
   * @return array<string, array{string, string}>
   *   The cases.
   */
  public static function providerCells(): array {
    return [
      'equals' => ['=1+1', "'=1+1"],
      'plus' => ['+SUM(A1)', "'+SUM(A1)"],
      'minus' => ['-12', "'-12"],
      'at' => ['@cmd', "'@cmd"],
      'tab' => ["\tx", "'\tx"],
      'carriage return' => ["\rx", "'\rx"],
      'plain' => ['AB-100', 'AB-100'],
      'inner trigger' => ['AB=100', 'AB=100'],
      'apostrophe' => ["'quoted", "'quoted"],
      // A value that itself starts with the protective apostrophe and a
      // trigger gets one more, or the import would strip the customer's own.
      'apostrophe before a trigger' => ["'-5", "''-5"],
      'apostrophes before a trigger' => ["''=1", "'''=1"],
      'apostrophe alone' => ["'", "'"],
      'empty' => ['', ''],
    ];
  }

  /**
   * Tests escaping and that unescaping reverses it.
   */
  #[DataProvider('providerCells')]
  public function testCellEscaping(string $value, string $escaped): void {
    $this->assertSame($escaped, CsvCell::escape($value));
    $this->assertSame($value, CsvCell::unescape(CsvCell::escape($value)));
  }

  /**
   * Tests that a typed apostrophe before a trigger is read as protection.
   */
  public function testUnescapeIsNarrow(): void {
    $this->assertSame('=x', CsvCell::unescape("'=x"));
    $this->assertSame("'x", CsvCell::unescape("'x"));
    $this->assertSame("'", CsvCell::unescape("'"));
  }

  /**
   * Tests writing, then reading back in chunks across byte offsets.
   */
  public function testWriteAndChunkedRead(): void {
    $path = $this->file();
    CsvWriter::start($path, ['part_number', 'sku', 'description']);
    CsvWriter::append($path, [
      ['AB-1', 'W-1', "Two\nlines"],
      ['=AB-2', 'W-2', 'Comma, "quoted"'],
    ]);
    CsvWriter::append($path, []);
    CsvWriter::append($path, [['AB-3', 'W-3', '']], ';');
    $contents = (string) file_get_contents($path);
    $this->assertStringStartsWith("\xEF\xBB\xBFpart_number,sku,description\r\n", $contents);
    $this->assertStringContainsString("AB-1,W-1,\"Two\nlines\"\r\n", $contents);
    $this->assertStringContainsString("'=AB-2,W-2,\"Comma, \"\"quoted\"\"\"\r\n", $contents);
    $this->assertStringEndsWith("AB-3;W-3;\r\n", $contents);

    $first = CsvReader::read($path, 0, 2);
    $this->assertSame([['part_number', 'sku', 'description'], ['AB-1', 'W-1', "Two\nlines"]], $first['records']);
    $this->assertFalse($first['eof']);
    $second = CsvReader::read($path, $first['offset'], 5);
    $this->assertSame([["'=AB-2", 'W-2', 'Comma, "quoted"'], ['AB-3;W-3;']], $second['records']);
    $this->assertTrue($second['eof']);
    $this->assertSame(4, CsvReader::count($path, 100));
    $this->assertSame(2, CsvReader::count($path, 2));
  }

  /**
   * Tests blank lines, a missing final newline and the byte order mark.
   */
  public function testReaderEdges(): void {
    $path = $this->file("\xEF\xBB\xBFa,b\r\n\r\n\r\nc,d");
    $read = CsvReader::read($path, 0, 10);
    $this->assertSame([['a', 'b'], ['c', 'd']], $read['records']);
    $this->assertTrue($read['eof']);
    $this->assertSame(2, CsvReader::count($path, 10));

    $empty = $this->file('');
    $this->assertSame(['records' => [], 'offset' => 0, 'eof' => TRUE], CsvReader::read($empty, 0, 10));

    $this->expectException(\RuntimeException::class);
    CsvReader::read('/no/such/file.csv', 0, 1);
  }

  /**
   * Tests byte order mark detection.
   */
  public function testByteOrderMarks(): void {
    $this->assertSame(['encoding' => 'UTF-8', 'length' => 3], CsvEncoding::detectBom($this->file("\xEF\xBB\xBFa,b")));
    $this->assertSame(['encoding' => 'UTF-16LE', 'length' => 2], CsvEncoding::detectBom($this->file("\xFF\xFEa\x00")));
    $this->assertSame(['encoding' => 'UTF-16BE', 'length' => 2], CsvEncoding::detectBom($this->file("\xFE\xFF\x00a")));
    $this->assertSame(['encoding' => 'UTF-32LE', 'length' => 4], CsvEncoding::detectBom($this->file("\xFF\xFE\x00\x00a\x00\x00\x00")));
    $this->assertNull(CsvEncoding::detectBom($this->file('a,b')));
    $this->assertNull(CsvEncoding::detectBom($this->file('')));
  }

  /**
   * Provides text, an encoding, and the text's bytes in it.
   *
   * @return array<string, array{string, string}>
   *   The cases: UTF-8 text and encoding.
   */
  public static function providerEncodings(): array {
    return [
      'Western European' => ["part_number,sku\r\nécrou-5,Größe\r\n", 'Windows-1252'],
      'Central European' => ["part_number,sku\r\nŻółw-1,W-1\r\n", 'ISO-8859-2'],
      'Cyrillic' => ["part_number,sku\r\nДЕТАЛЬ-5,W-1\r\n", 'Windows-1251'],
      'Japanese' => ["part_number,sku\r\n部品-１２,W-1\r\n", 'SJIS-win'],
      'Chinese' => ["part_number,sku\r\n零件-12,W-1\r\n", 'GB18030'],
      'UTF-16 with an emoji' => ["part_number,sku\r\nAB-🔧,W-1\r\n", 'UTF-16LE'],
    ];
  }

  /**
   * Tests converting files to UTF-8.
   */
  #[DataProvider('providerEncodings')]
  public function testConvert(string $text, string $encoding): void {
    $this->assertTrue(CsvEncoding::isSupported($encoding));
    $source = $this->file(mb_convert_encoding($text, $encoding, 'UTF-8'));
    $this->assertFalse(CsvEncoding::isUtf8($source) && $encoding !== 'UTF-8', 'The source is not UTF-8.');
    $destination = $this->file();
    CsvEncoding::convert($source, $destination, $encoding);
    $this->assertSame($text, file_get_contents($destination));
    $this->assertTrue(CsvEncoding::isUtf8($destination));
  }

  /**
   * Tests that chunk boundaries never split a character.
   */
  public function testConvertLargeFiles(): void {
    // Rows of mixed one- and two-byte characters push characters across
    // every 256 KiB read boundary sooner or later.
    $text = str_repeat("Ärger-1,🔧 W\r\n", 60000);
    foreach (['UTF-16LE', 'UTF-16BE', 'Windows-1252'] as $encoding) {
      $expected = $encoding === 'Windows-1252' ? str_replace('🔧', '?', $text) : $text;
      $source = $this->file(mb_convert_encoding($expected, $encoding, 'UTF-8'));
      $this->assertGreaterThan(262144 * 2, filesize($source));
      $destination = $this->file();
      CsvEncoding::convert($source, $destination, $encoding);
      $this->assertSame($expected, file_get_contents($destination), $encoding);
    }
    // A UTF-16 byte order mark is skipped.
    $source = $this->file("\xFF\xFE" . mb_convert_encoding("a,b\r\n", 'UTF-16LE', 'UTF-8'));
    $destination = $this->file();
    CsvEncoding::convert($source, $destination, 'UTF-16LE', 2);
    $this->assertSame("a,b\r\n", file_get_contents($destination));
  }

  /**
   * Tests encodings that cannot be read and invalid text.
   */
  public function testInvalid(): void {
    $this->assertFalse(CsvEncoding::isSupported(''));
    $this->assertFalse(CsvEncoding::isSupported('no-such-encoding'));
    $this->assertFalse(CsvEncoding::isSupported('BASE64'));
    $this->assertFalse(CsvEncoding::isSupported('UTF-8; rm -rf'));
    $this->assertTrue(CsvEncoding::isSupported('utf-8'));
    $this->assertTrue(CsvEncoding::isUtf8($this->file("plain ASCII\n")));
    $this->assertFalse(CsvEncoding::isUtf8($this->file("caf\xE9\n")));
    // Half a surrogate pair is not UTF-16.
    $this->expectException(\UnexpectedValueException::class);
    CsvEncoding::convert($this->file("a\x00\x3D\xD8"), $this->file(), 'UTF-16LE');
  }

}
