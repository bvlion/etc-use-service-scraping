<?php

declare(strict_types=1);

namespace Bvlion\Etc;

use UnexpectedValueException;

final class UsageDetails
{
    /** @return list<list<?string>> */
    public static function parse(string $csv): array
    {
        if (!mb_check_encoding($csv, 'SJIS')) {
            throw new UnexpectedValueException('利用明細CSVをShift_JISとして読み取れませんでした。');
        }

        $csv = mb_convert_encoding($csv, 'UTF-8', 'SJIS');
        $rows = [];
        $row = [];
        // PHPの標準CSV関数は、Rubyが区別する値なしと引用符付き空文字を同じ値にする。
        $fieldPattern = '~\G("[^"]*+(?:""[^"]*+)*+"|[^",\r\n]*)(,|\r\n|\n|\r|\z)~';
        for ($offset = 0, $size = strlen($csv); $offset < $size || $row !== []; ) {
            if (!preg_match($fieldPattern, $csv, $field, 0, $offset)) {
                throw new UnexpectedValueException('利用明細CSVの行を読み取れませんでした。');
            }
            $value = $field[1];
            $row[] = str_starts_with($value, '"') ? str_replace('""', '"', substr($value, 1, -1))
                : ($value === '' ? null : $value);
            $offset += strlen($field[0]);
            if ($field[2] !== ',') {
                $rows[] = $row;
                $row = [];
            }
        }
        $expectedHeader = [
            '利用年月日（自）', '時分（自）', '利用年月日（至）', '時分（至）', '利用ＩＣ（自）', '利用ＩＣ（至）',
            '割引前料金', 'ＥＴＣ割引額', '通行料金', '還元額適用料金', '後納料金', '車種', '車両番号', 'ＥＣカード番号', '備考',
        ];
        if (array_shift($rows) !== $expectedHeader) {
            throw new UnexpectedValueException('利用明細CSVの見出しが確認済みの形式と一致しません。');
        }
        foreach ($rows as $row) {
            if (count($row) !== count($expectedHeader) || $row[2] === null || $row[3] === null) {
                throw new UnexpectedValueException('利用明細CSVの明細行の列数または必須項目が正しくありません。');
            }
        }
        return $rows;
    }

    /**
     * @param list<list<?string>> $rows
     * @return array{latestDigest: ?string, hasStateMatch: bool, message: string}
     */
    public static function difference(array $rows, string $beforeHash): array
    {
        $newDetails = [];
        $latestDigest = null;
        $hasStateMatch = false;
        foreach (array_reverse($rows) as $row) {
            $entry = $row[0] !== null && $row[1] !== null ? $row[0] . ' ' . $row[1] : '';
            $exit = $row[2] . ' ' . $row[3];
            $amount = $row[8] === null ? '' : preg_replace('/(\d)(?=(\d{3})+(?!\d))/', '$1,', $row[8]) . ' 円';
            $detail = '入: ' . $entry . ($row[4] === null ? '' : ' = ' . $row[4]) . "\n"
                . '出: ' . $exit . ($row[5] === null ? '' : ' = ' . $row[5]) . "\n"
                . '暫定金額: ' . $amount . "\n";
            $digest = hash('sha256', $detail);
            if ($digest === $beforeHash) {
                $hasStateMatch = true;
                break;
            }
            $latestDigest ??= $digest;
            $newDetails[] = $detail;
        }
        return [
            'latestDigest' => $latestDigest,
            'hasStateMatch' => $hasStateMatch,
            'message' => $newDetails === [] ? '' : "新しい ETC の利用が確認されました！\n\n" . implode("\n\n", $newDetails),
        ];
    }
}
