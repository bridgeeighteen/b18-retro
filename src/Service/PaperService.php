<?php

declare(strict_types=1);

namespace B18Retro\Service;

use B18Retro\Exception\UpstreamException;

/**
 * Normalizes b18-exam paper payloads, strips answer fields and renders questions
 * for JSON (HTML), plain text and binary legacy clients.
 */
final class PaperService
{
    public function __construct(private readonly MarkdownPreparser $markdown)
    {
    }

    /**
     * @param array<string, mixed> $data Raw b18-exam paper response.
     * @return array{
     *   paper_id: ?int,
     *   duration_minutes: int,
     *   questions: list<array{id: int, question_html: string, question_text: string, options: array<string, string>}>
     * }
     */
    public function normalize(array $data): array
    {
        $paper = isset($data['paper']) && is_array($data['paper']) ? $data['paper'] : $data;
        $questionsRaw = $paper['questions'] ?? $data['questions'] ?? null;
        if (!is_array($questionsRaw)) {
            throw new UpstreamException(502, 'upstream_invalid_response', 'b18-exam 返回的试卷缺少题目列表');
        }

        $questions = [];
        $autoIndex = 0;
        foreach ($questionsRaw as $question) {
            if (!is_array($question)) {
                throw new UpstreamException(502, 'upstream_invalid_response', 'b18-exam 返回的题目格式无效');
            }
            $autoIndex++;
            $idRaw = $question['id'] ?? $question['question_id'] ?? $autoIndex;
            $id = is_numeric($idRaw) ? (int) $idRaw : $autoIndex;

            $markdown = $question['question']
                ?? $question['question_md']
                ?? $question['stem']
                ?? $question['content']
                ?? $question['text']
                ?? $question['markdown']
                ?? '';
            if (!is_string($markdown)) {
                throw new UpstreamException(502, 'upstream_invalid_response', 'b18-exam 返回的题干格式无效');
            }

            $optionsRaw = $question['options'] ?? $question['choices'] ?? [];
            $options = $this->normalizeOptions($optionsRaw);

            $questions[] = [
                'id' => $id,
                'question_html' => $this->markdown->toHtml($markdown),
                'question_text' => $this->markdown->toText($markdown),
                'options' => $options,
            ];
        }

        $paperIdRaw = $paper['paper_id'] ?? $data['paper_id'] ?? $paper['id'] ?? $data['id'] ?? null;
        $durationRaw = $paper['duration_minutes'] ?? $data['duration_minutes'] ?? $paper['duration'] ?? $data['duration'] ?? 20;

        return [
            'paper_id' => is_numeric($paperIdRaw) ? (int) $paperIdRaw : null,
            'duration_minutes' => max(1, (int) $durationRaw),
            'questions' => $questions,
        ];
    }

    /**
     * @param array{paper_id: ?int, duration_minutes: int, questions: list<array{id: int, question_html: string, question_text: string, options: array<string, string>}>} $paper
     * @return array<string, mixed>
     */
    public function toJsonPayload(array $paper, string $sessionId): array
    {
        $questions = [];
        foreach ($paper['questions'] as $question) {
            $options = $question['options'];
            $questions[] = [
                'id' => $question['id'],
                'question_html' => $question['question_html'],
                'options' => empty($options) ? new \stdClass() : $options,
            ];
        }

        return [
            'session_id' => $sessionId,
            'paper_id' => $paper['paper_id'],
            'questions' => $questions,
            'duration_minutes' => $paper['duration_minutes'],
        ];
    }

    /**
     * @param array{questions: list<array{id: int, question_html: string, question_text: string, options: array<string, string>}>} $paper
     */
    public function toText(array $paper): string
    {
        $blocks = [];
        foreach ($paper['questions'] as $question) {
            $lines = [$question['question_text']];
            foreach ($question['options'] as $key => $text) {
                $lines[] = $key . '. ' . $text;
            }
            $blocks[] = implode("\n", $lines);
        }

        return implode("\n\n", $blocks) . (empty($blocks) ? '' : "\n");
    }

    /**
     * Little-endian binary protocol for NDS:
     *   uint16 question_count
     *   per question:
     *     uint32 id
     *     uint16 stem_byte_length + stem UTF-8
     *     uint8 option_count
     *     per option:
     *       uint8 key_byte_length + key UTF-8
     *       uint16 text_byte_length + text UTF-8
     *
     * @param array{questions: list<array{id: int, question_html: string, question_text: string, options: array<string, string>}>} $paper
     */
    public function toBinary(array $paper): string
    {
        $questions = $paper['questions'];
        $out = pack('v', min(count($questions), 65535));

        foreach (array_slice($questions, 0, 65535) as $question) {
            $id = max(0, min(4294967295, $question['id']));
            $stem = self::utf8Cut($question['question_text'], 65535);
            $out .= pack('V', $id);
            $out .= pack('v', strlen($stem)) . $stem;

            $options = array_slice($question['options'], 0, 255, true);
            $out .= pack('C', count($options));
            foreach ($options as $key => $text) {
                $keyBytes = self::utf8Cut((string) $key, 255);
                $textBytes = self::utf8Cut((string) $text, 65535);
                $out .= pack('C', strlen($keyBytes)) . $keyBytes;
                $out .= pack('v', strlen($textBytes)) . $textBytes;
            }
        }

        return $out;
    }

    /**
     * @param mixed $raw
     * @return array<string, string>
     */
    private function normalizeOptions(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $options = [];
        $isList = array_is_list($raw);
        $auto = 0;
        foreach ($raw as $key => $value) {
            if (is_array($value)) {
                $optionKey = $value['key'] ?? $value['id'] ?? $value['label'] ?? null;
                $optionText = $value['text'] ?? $value['content'] ?? $value['value'] ?? $value['label'] ?? null;
                if ($optionText === null) {
                    continue;
                }
                if (!is_string($optionKey) && !is_int($optionKey)) {
                    $optionKey = chr(65 + $auto);
                }
                if (is_string($optionKey) && (strlen($optionKey) > 4 || !preg_match('/^[A-Za-z0-9]+$/', $optionKey))) {
                    // A long "key" is probably the label text itself; use the automatic letter key.
                    if ($optionKey === $optionText) {
                        $optionKey = chr(65 + $auto);
                    }
                }
                $name = strtoupper((string) $optionKey);
                if (preg_match('/^[A-Z]$/', $name) !== 1) {
                    $name = $auto < 26 ? chr(65 + $auto) : (string) ($auto + 1);
                }
                $options[$name] = is_scalar($optionText) ? (string) $optionText : '';
                $auto++;
                continue;
            }

            if ($isList) {
                $name = $auto < 26 ? chr(65 + $auto) : (string) ($auto + 1);
                $options[$name] = is_scalar($value) ? (string) $value : '';
                $auto++;
                continue;
            }

            $name = is_int($key) ? ($auto < 26 ? chr(65 + $auto) : (string) ($auto + 1)) : strtoupper((string) $key);
            $options[$name] = is_scalar($value) ? (string) $value : '';
            $auto++;
        }

        return $options;
    }

    private static function utf8Cut(string $value, int $maxBytes): string
    {
        if (strlen($value) <= $maxBytes) {
            return $value;
        }
        if (function_exists('mb_strcut')) {
            return mb_strcut($value, 0, $maxBytes, 'UTF-8');
        }

        return substr($value, 0, $maxBytes);
    }
}
