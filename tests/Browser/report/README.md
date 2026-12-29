# Report designer smoke test

Use a disposable localhost installation with the Exment test data, Chrome, the Playwright Node package and the report designer feature enabled for a test administrator. This test writes and deletes designs. Supply REPORT_BASE_URL including the trailing slash and admin prefix, REPORT_USER, REPORT_PASSWORD, REPORT_PARENT and REPORT_CHILD (numeric IDs of parent_table and child_table), and REPORT_EDGE (d followed by their relation ID). Keep credentials out of version control.

Run `node tests/Browser/report/designer.cjs` from the package root. The test checks dragging, resizing, expression entry, saving and reopening, publication, PDF and ZIP signatures, duplication, deletion, repeated detail and nested output. It fails on browser errors. Run the separate PHPUnit suites ReportFormulaTest and ReportDesignerTest in the host application.

日本語のテストデータを入れた専用の localhost 環境で実行してください。帳票を作成・削除します。Chrome と Playwright を用意し、テスト管理者の帳票機能を有効にします。REPORT_BASE_URL に末尾が / の管理画面 URL、REPORT_USER と REPORT_PASSWORD にテスト用の認証情報、REPORT_PARENT と REPORT_CHILD に parent_table と child_table の ID、REPORT_EDGE に d とリレーション ID をつなげた値を設定します。認証情報はコミットしません。

パッケージのルートで `node tests/Browser/report/designer.cjs` を実行します。ドラッグ、サイズ変更、式の入力、保存と再読込、公開、PDF と ZIP の先頭、複製、削除、明細とサブレポートを確認します。別途アプリ側で PHPUnit の ReportFormulaTest と ReportDesignerTest も実行します。

For a round-trip barcode check, install Poppler (pdftoppm), Pillow and zxing-cpp in the test environment. Set REPORT_DECODER to the path of the Python interpreter and run the same test. It submits an eleven-symbol design to the preview endpoint, rasterizes the returned PDF at 250 dpi and verifies every decoded payload. These dependencies are for testing only.

読取試験を行う場合は検証環境に Poppler の pdftoppm、Pillow、zxing-cpp を入れ、REPORT_DECODER に Python の実行ファイルのパスを指定して同じテストを実行します。プレビューした PDF を 250 dpi で画像化し、11種類のコードの読取結果を照合します。本番環境には不要です。
