<?php
declare(strict_types=1);

/**
 * Reads question banks in two formats:
 *
 * 1. The legacy text format, one question per line:
 *      Question text:|{'Option A'_'Option B'_'Option C'_'Option D'}|{C}
 *    The answer may be A-E or BONUS (every candidate gets the mark).
 *
 * 2. CSV with a header row: question, option_a, option_b, option_c, option_d, option_e, answer
 *    (a, b, c, d, e are accepted for the option columns; option_e may be left out).
 */
final class QuestionParser
{
    /** @return array{questions: array<int, array>, errors: string[]} */
    public static function parseFile(string $path, string $originalName = ''): array
    {
        $name = strtolower($originalName !== '' ? $originalName : $path);
        $content = (string)file_get_contents($path);
        if (substr($name, -4) === '.csv') {
            return self::parseCsv($content);
        }
        return self::parseText($content);
    }

    public static function parseText(string $content): array
    {
        $content = self::cleanEncoding($content);
        // A typed exam paper (numbered questions, (a)-(d) options, answer key at the end)
        // has no line in the old question|{options}|{answer} form.
        if (!preg_match("/\\|\\s*\\{.*\\}\\s*\\|\\s*\\{/u", $content)) {
            return self::parsePaper($content);
        }
        $questions = [];
        $errors = [];
        foreach (preg_split('/\r\n|\r|\n/', $content) as $i => $line) {
            $line = trim($line);
            if ($line === '' || strpos($line, '|') === false) {
                continue;
            }
            $lineNo = $i + 1;
            $parts = explode('|', $line);
            if (count($parts) < 3) {
                $errors[] = "Line $lineNo: expected question|{options}|{answer}.";
                continue;
            }
            // The answer is the last {..} part; options are the part before it.
            $answerPart = trim(array_pop($parts));
            $optionPart = trim(array_pop($parts));
            $body = trim(implode('|', $parts));

            $body = preg_replace('/:\s*$/u', '', $body);            // separator colon
            $body = preg_replace('/^\d{1,4}\s*[.)]\s+/u', '', $body); // "51. " numbering
            if ($body === '') {
                $errors[] = "Line $lineNo: the question text is empty.";
                continue;
            }
            if (!preg_match('/^\{\s*(BONUS|[A-Ea-e])\s*\}/u', $answerPart, $m)) {
                $errors[] = "Line $lineNo: the answer must be {A} to {E} or {BONUS}.";
                continue;
            }
            $optionPart = preg_replace("/^\{\s*'?/u", '', $optionPart);
            $optionPart = preg_replace("/'?\s*\}$/u", '', $optionPart);
            $options = array_map('trim', explode("'_'", $optionPart));
            $q = self::build($body, $options, strtoupper($m[1]), "Line $lineNo", $errors);
            if ($q) {
                $questions[] = $q;
            }
        }
        return ['questions' => $questions, 'errors' => $errors];
    }

    /**
     * A paper as typed in Word, then pasted or saved as plain text:
     *
     *   1. The first modern nurse to define nursing is
     *   (a) Florence Nightingale          also: a) a. A. A) and options on one line
     *   (b) Virginia Henderson
     *   ...
     *   Marking scheme                     or: Answers, Answer key, Key
     *   1. B
     *   2. C                               also: 1-B, 1) b, 1 B, several per line
     *
     * Text before question 1 (the paper's title) is ignored. A line that starts with
     * a number counts as a new question only when it is the next number in turn.
     */
    public static function parsePaper(string $content): array
    {
        $content = str_replace(["\t", "\xE2\x80\x8B"], [' ', ''], $content);
        $lines = preg_split('/\r\n|\r|\n/', $content);

        // Split off the answer key.
        $keyText = '';
        foreach ($lines as $i => $line) {
            if (preg_match('/^\s*(marking\s*scheme|answer\s*key|answers?|keys?|correct\s*answers?|solutions?)\s*[:.\-]?\s*$/iu', $line)) {
                $keyText = implode("\n", array_slice($lines, $i + 1));
                $lines = array_slice($lines, 0, $i);
                break;
            }
        }
        if ($keyText === '') {
            return ['questions' => [], 'errors' => ['No answer key found. Put a line that says "Marking scheme" (or "Answers") after the last question, followed by the answers: 1. B, 2. C, and so on.']];
        }
        $key = [];
        preg_match_all('/(?<![\d\w])(\d{1,4})\s*[.):\-]?\s*\(?(BONUS|[A-Ea-e])\)?(?![A-Za-z])/u', $keyText, $mm, PREG_SET_ORDER);
        foreach ($mm as $m) {
            $key[(int)$m[1]] = strtoupper($m[2]);
        }

        // Gather each question's lines.
        $raw = [];
        $last = 0;
        foreach ($lines as $line) {
            $line = trim(preg_replace('/\s+/u', ' ', $line));
            if ($line === '') {
                continue;
            }
            if (preg_match('/^(\d{1,4})\s*(?:[.)]|(?=\s)|(?=[\x{2026}_.]))\s*(.*)$/u', $line, $m)
                && ($last === 0 || (int)$m[1] === $last + 1)) {
                $last = (int)$m[1];
                $raw[$last] = [$m[2]];
                continue;
            }
            if ($last) {
                $raw[$last][] = $line;
            }
        }
        if (!$raw) {
            return ['questions' => [], 'errors' => ['No numbered questions found. Each question should start with its number, like "1." or "2)".']];
        }

        $questions = [];
        $errors = [];
        foreach ($raw as $num => $parts) {
            $body = '';
            $options = [];
            foreach ($parts as $line) {
                // A new option starts a line: (a) a) a. A. A) - in the right order.
                $next = chr(97 + count($options));
                if (count($options) < 5 && preg_match('/^\(?(' . $next . ')[.)]\s*(.*)$/iu', $line, $m)) {
                    $options[] = $m[2];
                } elseif ($options) {
                    $options[count($options) - 1] .= ' ' . $line;
                } else {
                    $body .= ($body === '' ? '' : ' ') . $line;
                }
            }
            // Options written inside the question line or on one line: "... EXCEPT (a) fertility."
            $all = $body;
            foreach ($options as $k => $o) {
                $all .= ' (' . chr(97 + $k) . ') ' . $o;
            }
            $pieces = preg_split('/\s*\(([a-eA-E])\)\s*/u', $all, -1, PREG_SPLIT_DELIM_CAPTURE);
            $body = trim((string)array_shift($pieces));
            $options = [];
            for ($i = 0; $i + 1 < count($pieces); $i += 2) {
                if (strtolower($pieces[$i]) === chr(97 + count($options))) {
                    $options[] = trim($pieces[$i + 1]);
                } elseif ($options) {
                    $options[count($options) - 1] .= ' (' . $pieces[$i] . ') ' . trim($pieces[$i + 1]);
                } else {
                    $body .= ' (' . $pieces[$i] . ') ' . trim($pieces[$i + 1]);
                }
            }
            if (!isset($key[$num])) {
                $errors[] = "Question $num: no answer in the marking scheme.";
                continue;
            }
            $q = self::build($body, $options, $key[$num], "Question $num", $errors);
            if ($q) {
                $questions[] = $q;
            }
        }
        foreach (array_diff(array_keys($key), array_keys($raw)) as $n) {
            $errors[] = "The marking scheme has an answer for $n, but there is no question $n.";
        }
        return ['questions' => $questions, 'errors' => $errors];
    }

    public static function parseCsv(string $content): array
    {
        $content = self::cleanEncoding($content);
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $content);
        rewind($fh);
        $header = null;
        $questions = [];
        $errors = [];
        $row = 0;
        while (($cols = fgetcsv($fh)) !== false) {
            $row++;
            if ($header === null) {
                $header = array_map(function ($h) {
                    return strtolower(trim((string)$h));
                }, $cols);
                if (!in_array('question', $header, true) || !in_array('answer', $header, true)) {
                    return ['questions' => [], 'errors' => ['The CSV needs a header row with at least: question, option_a, option_b, answer.']];
                }
                continue;
            }
            $r = [];
            foreach ($header as $k => $h) {
                $r[$h] = trim((string)($cols[$k] ?? ''));
            }
            if (implode('', $r) === '') {
                continue;
            }
            $options = [];
            foreach (['a', 'b', 'c', 'd', 'e'] as $l) {
                $options[] = $r['option_' . $l] ?? ($r[$l] ?? '');
            }
            $answer = strtoupper($r['answer'] ?? '');
            if (!preg_match('/^(BONUS|[A-E])$/', $answer)) {
                $errors[] = "Row $row: the answer must be A to E or BONUS.";
                continue;
            }
            $q = self::build($r['question'] ?? '', $options, $answer, "Row $row", $errors);
            if ($q && !empty($r['image'])) {
                $q['image_ref'] = basename($r['image']);
            }
            if ($q) {
                $questions[] = $q;
            }
        }
        fclose($fh);
        return ['questions' => $questions, 'errors' => $errors];
    }

    private static function build(string $body, array $options, string $answer, string $where, array &$errors): ?array
    {
        $options = array_values(array_slice($options, 0, 5));
        // Drop empty options from the end.
        while ($options && trim((string)end($options)) === '') {
            array_pop($options);
        }
        if (trim($body) === '') {
            $errors[] = "$where: the question text is empty.";
            return null;
        }
        if (count($options) < 2) {
            $errors[] = "$where: a question needs at least two options.";
            return null;
        }
        foreach ($options as $k => $o) {
            if (trim($o) === '') {
                $errors[] = "$where: option " . chr(65 + $k) . ' is empty.';
                return null;
            }
        }
        if ($answer !== 'BONUS' && (ord($answer) - 65) >= count($options)) {
            $errors[] = "$where: the answer is $answer but there are only " . count($options) . ' options.';
            return null;
        }
        // A picture is named in the question text as [img:heart.jpg] and uploaded separately.
        $imageRef = null;
        if (preg_match('/\[(?:img|image|picture|diagram)\s*:\s*([^\]]+)\]/iu', $body, $m)) {
            $imageRef = basename(trim($m[1]));
            $body = trim(preg_replace('/\s*\[(?:img|image|picture|diagram)\s*:\s*[^\]]+\]\s*/iu', ' ', $body));
        }
        $letters = ['a', 'b', 'c', 'd', 'e'];
        $q = ['body' => trim($body), 'correct' => $answer, 'image_ref' => $imageRef];
        foreach ($letters as $k => $l) {
            $q['option_' . $l] = isset($options[$k]) ? trim($options[$k]) : null;
        }
        return $q;
    }

    private static function cleanEncoding(string $s): string
    {
        $s = preg_replace('/^\xEF\xBB\xBF/', '', $s);
        if (!mb_check_encoding($s, 'UTF-8')) {
            $s = mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
        }
        return str_replace("\xC2\xA0", ' ', $s); // non-breaking spaces
    }
}
