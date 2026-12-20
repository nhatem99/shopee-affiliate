<?php

namespace App\Services\SharedDatabase;

use App\Support\SiteDatabase;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * DB chung của dealngon có dùng được cho code trang này không (shared-db:check, và bước đầu của
 * shared-db:cutover).
 *
 * Cấu trúc các bảng chung do migration bên dealngon quyết. Bên này vẫn chạy đủ migration vào DB
 * riêng, nên bản dựng ở DB riêng chính là "code trang này cần những cột gì" — đem so với DB chung:
 *  - DB chung thiếu cột trang này dùng => truy vấn bên này vỡ.
 *  - DB chung có cột bắt buộc (NOT NULL, không mặc định) trang này không biết => tạo dòng mới từ
 *    đây (đăng ký, điểm danh, rút tiền...) vỡ.
 */
class SchemaCheck
{
    /**
     * @return array{errors: list<string>, warnings: list<string>}
     */
    public function run(): array
    {
        $errors = [];
        $warnings = [];

        if ($this->sameDatabase()) {
            return ['errors' => ['SHARED_DB_* đang trỏ vào chính DB riêng của trang này (DB_*). Phải là DB của dealngon.'], 'warnings' => []];
        }

        try {
            $shared = DB::connection(SiteDatabase::SHARED);
            $shared->getPdo();
        } catch (Throwable $e) {
            return ['errors' => ['Không kết nối được DB chung (SHARED_DB_*): '.$e->getMessage()], 'warnings' => []];
        }

        $local = Schema::connection(SiteDatabase::localName());
        $remote = Schema::connection(SiteDatabase::SHARED);

        foreach (SiteDatabase::SHARED_TABLES as $table) {
            if (! $remote->hasTable($table)) {
                $errors[] = "DB chung thiếu bảng {$table}.";

                continue;
            }

            if (! $local->hasTable($table)) {
                $warnings[] = "DB riêng chưa có bảng {$table} (chưa migrate?) — không so được cột.";

                continue;
            }

            $mine = collect($local->getColumns($table))->keyBy('name');
            $theirs = collect($remote->getColumns($table))->keyBy('name');

            foreach ($mine->keys()->diff($theirs->keys()) as $column) {
                $errors[] = "DB chung: bảng {$table} thiếu cột {$column} mà code trang này dùng.";
            }

            foreach ($theirs->except($mine->keys()->all()) as $column) {
                if (! $column['nullable'] && $column['default'] === null && ! $column['auto_increment']) {
                    $errors[] = "DB chung: cột {$table}.{$column['name']} bắt buộc (NOT NULL, không mặc định) mà trang này không biết — tạo dòng mới từ đây sẽ lỗi.";
                }
            }
        }

        if (! $remote->hasTable('import_mappings')) {
            $warnings[] = 'DB chung chưa có bảng import_mappings (công cụ Nhập khách của dealngon) — shared-db:cutover cần bảng này để đổi id khách cũ sang id DB chung.';
        }

        return ['errors' => $errors, 'warnings' => [...$warnings, ...$this->grantWarnings($shared)]];
    }

    private function sameDatabase(): bool
    {
        $local = (array) config('database.connections.'.SiteDatabase::localName());
        $shared = (array) config('database.connections.'.SiteDatabase::SHARED);

        $key = fn (array $c) => implode('|', [$c['driver'] ?? '', $c['host'] ?? '', $c['port'] ?? '', $c['database'] ?? '', $c['url'] ?? '']);

        return $key($local) === $key($shared);
    }

    /**
     * Tài khoản MySQL bên này chỉ nên có SELECT/INSERT/UPDATE/DELETE trên DB chung: lỡ tay
     * migrate:fresh vào đó là mất khách của cả hai trang.
     *
     * @return list<string>
     */
    private function grantWarnings(Connection $shared): array
    {
        if (! in_array($shared->getDriverName(), ['mysql', 'mariadb'], true)) {
            return [];
        }

        try {
            $grants = collect($shared->select('SHOW GRANTS'))->map(fn ($row) => (string) array_values((array) $row)[0]);
        } catch (Throwable) {
            return [];
        }

        $risky = $grants->first(fn (string $line) => preg_match('/\b(ALL PRIVILEGES|ALTER|DROP|CREATE|INDEX|REFERENCES)\b/', $line) === 1);

        return $risky === null ? [] : [
            'Tài khoản MySQL của DB chung có quyền đổi cấu trúc ('.$risky.'). Nên chỉ cấp SELECT, INSERT, UPDATE, DELETE.',
        ];
    }
}
