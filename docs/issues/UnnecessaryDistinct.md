---
title: "Unnecessary DISTINCT"
severity: "LOW"
category: "Performance"
description: "既にユニークな列に対する不要なDISTINCTを検出します"
recommended: true
---

# UnnecessaryDistinct

## 概要
- 重要度: LOW
- カテゴリ: Performance
- 説明: 主キーの全列を含む単一テーブルの結果セットに対して、不要なDISTINCT演算を行っている状態を検出します

## 検出パターン

### EXPLAIN出力での特徴
```json
{
  "query_block": {
    "ordering_operation": {
      "duplicates_removal": {        // DISTINCT の重複除去
        "using_filesort": false,
        "table": {
          "table_name": "orders",
          "access_type": "ref"
        }
      }
    }
  }
}
```

判定は EXPLAIN と SQL 文と schema で行います。`SELECT DISTINCT` で始まり FROM が単一テーブル（JOIN やカンマ区切りなし）の文で、SELECT リストに主キー（`information_schema` の `COLUMN_KEY = 'PRI'`）の全列が含まれていれば、各行は主キーで既に一意なので DISTINCT は不要です。`*` は `INVISIBLE` でない全列を含むとみなします。`*` より前の項目がすべて列で、`*` が主キーの全列を含むときは、`*` の後ろの項目が何であっても検出します（`SELECT DISTINCT *, DATE(created_at)`）。それ以外では、SELECT リストに関数呼び出しがある場合は判定しません（`SELECT DISTINCT DATE(created_at), o.*` も判定しません）。引用符のない数字で始まる語（`1`、`0x10`、`1.id`）と、値や修飾子として読まれるキーワード（`NULL`、`CURRENT_DATE`、`BINARY` など）で始まる項目も、列ではないので判定しません。`SELECT` が 2 つ以上ある文（派生テーブルや `SELECT` のサブクエリ）、`GROUP BY` のある文、プランが読むテーブルが FROM のテーブル 1 つだけでない文も判定しません。結合の相手と `WITH ROLLUP` の集計行が行を増やし、派生テーブルが列名を付け替えるためです。引用符で囲んだ名前（バッククォート、`ANSI_QUOTES` では二重引用符も）に空白・カンマ・ピリオド・引用符などの記号がある文、文字列リテラルの外にマルチバイト文字のある文、バージョン付きコメント（`/*!80400 ... */`）のある文も判定しません。記号やマルチバイト文字のある名前は SELECT リストと FROM の読み分けを誤らせ、バージョン付きコメントはサーバーが読み飛ばすことのある本体が書き換えた文に入るためです。

### 主な検出条件
1. SQL が `SELECT DISTINCT` で始まり、FROM が単一テーブルで、`SELECT` がほかになく、`GROUP BY` がなく、プランが読むテーブルがそのテーブル 1 つであること。引用符で囲んだ名前に記号がなく、文字列リテラルの外にマルチバイト文字がなく、バージョン付きコメントがないこと
2. EXPLAIN に `duplicates_removal` があること
3. SELECT リストに主キーの全列（複合主キーならその全て）が含まれること。`*` は `INVISIBLE` な列を含まない
4. 提案は書き換え（`rewrite`）。`DISTINCT` を除いた文を `sql` に含む

## パフォーマンスへの影響

### 定量的指標
- 実行時間: 5-15%増加（小規模データ）
- メモリ使用: 重複除去のための一時バッファ
- CPU使用率: 比較演算のオーバーヘッド

### スケーラビリティ
- 大量データでは重複チェックコストが増加
- ソート済みデータでも追加の比較処理が発生
- メモリ使用量が結果セットサイズに比例

## 例

### 問題のあるパターン

```sql
-- 主キーを含むDISTINCT（不要）
SELECT DISTINCT id, created_at
FROM orders
WHERE user_id = 1;
```

### 推奨されるパターン

```sql
-- DISTINCTを削除
SELECT id, created_at
FROM orders
WHERE user_id = 1;
```

## 改善策の優先順位

1. DISTINCT削除
    - 難易度: 低
    - 効果: 小～中
    - リスク: なし（ロジックが正しい場合）
    - 必要リソース: コード修正のみ

2. ユニーク性の検証
    - 難易度: 中
    - 効果: データ整合性向上
    - リスク: 既存データの問題発覚
    - 必要リソース: テスト工数

## 無視してよい場合

1. ドキュメント目的
    - 意図を明示するため
    - チーム規約

2. 将来の拡張性
    - JOIN の追加やスキーマ変更の予定があり、主キーによる一意性が保てなくなる

## トラブルシューティング

### 調査手順

1. 制約の確認
```sql
SHOW CREATE TABLE table_name;
SHOW INDEX FROM table_name;
```

2. 実際のデータ確認
```sql
-- 重複があるか確認
SELECT column1, column2, COUNT(*)
FROM table_name
GROUP BY column1, column2
HAVING COUNT(*) > 1;
```

### 一般的な誤認識パターン

1. サブクエリの結果
    - 原因: サブクエリが重複を返す可能性
    - 対策: サブクエリ側で重複除去

2. 集約関数との併用
    - 原因: GROUP BYとDISTINCTの混同
    - 対策: GROUP BYの使用

## 参考資料

- [MySQL: SELECT DISTINCT Optimization](https://dev.mysql.com/doc/refman/8.0/en/distinct-optimization.html)
- [MySQL: PRIMARY KEY Optimization](https://dev.mysql.com/doc/refman/8.0/en/optimization-indexes.html)
