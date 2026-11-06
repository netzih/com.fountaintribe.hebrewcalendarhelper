<?php

namespace Civi\Hebrewcalendarhelper\Shabbat;

/**
 * Summaries of each week's Torah reading, for the {shabbat.parsha_summary*} tokens. The text is
 * in the extension's parsha/ folder, one Markdown file per book, plus the Yom Tov readings and
 * the special Shabbatot. The format is explained at the top of parsha/1-genesis.md.
 *
 * The text uses Sephardic spellings. With Ashkenazi transliteration, the words listed in
 * parsha/ashkenazi.txt are respelled (Shabbat => Shabbos).
 */
class Summaries {

  /**
   * @var array|null
   *   Lower-case name => ['name', 'reading', 'short', 'paragraphs'], once loaded.
   */
  private static ?array $entries = NULL;

  /**
   * @var array|null
   *   Sephardic => Ashkenazi spellings, once loaded.
   */
  private static ?array $ashkenazi = NULL;

  /**
   * The summary for a week from Calendar::current(): its portions (both parts of a double
   * portion), followed by any special Shabbat.
   *
   * @return array|null
   *   ['reading' => 'Exodus 35:1–38:20', 'short' => '...', 'paragraphs' => ['...', ...]], or
   *   NULL when there is no summary for that Shabbat.
   * @param string $style
   *   The transliteration setting: 'a' for Ashkenazi spellings; otherwise Sephardic.
   */
  public static function forWeek(?array $week, string $style = 's'): ?array {
    $parts = [];
    foreach ($week['portions'] ?? [] as $portion) {
      $parts = array_merge($parts, self::find($portion));
    }
    $special = [];
    foreach ($week['special'] ?? [] as $name) {
      if ($entry = self::entry($name)) {
        $special[] = $entry;
      }
    }
    if (!$parts && !$special) {
      return NULL;
    }
    $all = array_merge($parts, $special);
    $spell = $style === 'a'
      ? fn(string $text) => self::respell($text, self::ashkenazi())
      : fn(string $text) => $text;
    return [
      'reading' => implode('; ', array_filter(array_column($parts, 'reading'))),
      'short' => $spell(implode(' ', array_filter(array_column($all, 'short')))),
      'paragraphs' => array_map($spell, array_merge(...array_column($all, 'paragraphs'))),
    ];
  }

  /**
   * Replaces whole words and phrases in $text, longest first.
   *
   * @param array $spellings
   *   From => to.
   */
  public static function respell(string $text, array $spellings): string {
    if (!$spellings) {
      return $text;
    }
    $from = array_keys($spellings);
    usort($from, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    $pattern = '/(?<![\p{L}\p{N}])(?:' . implode('|', array_map(fn($f) => preg_quote($f, '/'), $from)) . ')(?![\p{L}\p{N}])/u';
    return preg_replace_callback($pattern, fn($m) => $spellings[$m[0]], $text);
  }

  /**
   * The Sephardic => Ashkenazi spellings in parsha/ashkenazi.txt.
   */
  public static function ashkenazi(): array {
    if (self::$ashkenazi === NULL) {
      $lines = preg_grep('/^\s*#/', file(self::directory() . '/ashkenazi.txt') ?: [], PREG_GREP_INVERT);
      self::$ashkenazi = Calendar::parseOverrides(implode("\n", $lines));
    }
    return self::$ashkenazi;
  }

  /**
   * The entries for a portion: one, or for a double portion such as "Vayakhel-Pekudei", one
   * for each part. Empty if any part is missing, rather than half a summary.
   */
  public static function find(?string $name): array {
    if ($name === NULL || $name === '') {
      return [];
    }
    // "Lech-Lecha" is one portion with a hyphen in its name.
    if ($entry = self::entry($name)) {
      return [$entry];
    }
    $parts = [];
    foreach (explode('-', $name) as $part) {
      $entry = self::entry($part);
      if (!$entry) {
        return [];
      }
      $parts[] = $entry;
    }
    return count($parts) > 1 ? $parts : [];
  }

  public static function entry(string $name): ?array {
    return self::entries()[mb_strtolower(trim($name))] ?? NULL;
  }

  /**
   * All the summaries, keyed by lower-case name.
   */
  public static function entries(): array {
    if (self::$entries === NULL) {
      self::$entries = [];
      foreach (glob(self::directory() . '/*.md') ?: [] as $file) {
        foreach (self::parse((string) file_get_contents($file)) as $entry) {
          self::$entries[mb_strtolower($entry['name'])] = $entry;
        }
      }
    }
    return self::$entries;
  }

  /**
   * Reads the entries out of one file: a "## Name" heading, "Reading:" and "Short:" lines,
   * then paragraphs separated by blank lines. HTML comments are skipped.
   */
  public static function parse(string $markdown): array {
    $markdown = preg_replace('/<!--.*?-->/s', '', $markdown);
    $entries = [];
    $current = NULL;
    $paragraph = [];
    $flush = function () use (&$current, &$paragraph) {
      if ($current !== NULL && $paragraph) {
        $current['paragraphs'][] = implode(' ', $paragraph);
      }
      $paragraph = [];
    };

    foreach (preg_split('/\R/u', $markdown) as $line) {
      $line = trim($line);
      if (preg_match('/^##\s+(.+)$/u', $line, $m)) {
        $flush();
        if ($current !== NULL) {
          $entries[] = $current;
        }
        $current = ['name' => trim($m[1]), 'reading' => '', 'short' => '', 'paragraphs' => []];
      }
      elseif ($current === NULL) {
        continue;
      }
      elseif ($line === '') {
        $flush();
      }
      elseif (!$current['paragraphs'] && !$paragraph && preg_match('/^(Reading|Short):\s*(.*)$/u', $line, $m)) {
        $current[strtolower($m[1])] = $m[2];
      }
      else {
        $paragraph[] = $line;
      }
    }
    $flush();
    if ($current !== NULL) {
      $entries[] = $current;
    }
    return $entries;
  }

  /**
   * The full summary as HTML paragraphs. Like the schedule block, it sets no fonts or colours.
   */
  public static function html(?array $summary): string {
    if (empty($summary['paragraphs'])) {
      return '';
    }
    $html = '';
    foreach ($summary['paragraphs'] as $paragraph) {
      $html .= '<p>' . htmlspecialchars($paragraph, ENT_QUOTES) . '</p>';
    }
    return '<div class="parsha-summary">' . $html . '</div>';
  }

  private static function directory(): string {
    return dirname(__DIR__, 3) . '/parsha';
  }

  /**
   * Forgets the loaded summaries; for tests.
   */
  public static function reset(): void {
    self::$entries = NULL;
    self::$ashkenazi = NULL;
  }

}
