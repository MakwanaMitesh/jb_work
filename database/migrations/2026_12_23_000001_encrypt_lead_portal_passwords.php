<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ITR and GST portal passwords were stored as plain text: encrypt them (App\Casts\EncryptedSecret).
 * The columns become TEXT because the encrypted value is longer than 100 characters.
 */
return new class extends Migration
{
    private const COLUMNS = ['itr_password', 'gst_password'];

    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            foreach (self::COLUMNS as $column) {
                $table->text($column)->nullable()->change();
            }
        });

        DB::table('leads')->select(['id', ...self::COLUMNS])->orderBy('id')->chunkById(200, function ($rows) {
            foreach ($rows as $row) {
                $update = [];
                foreach (self::COLUMNS as $column) {
                    $value = $row->{$column};
                    if ($value === null || $value === '' || $this->isEncrypted($value)) {
                        continue;
                    }
                    $update[$column] = Crypt::encryptString($value);
                }
                if ($update) {
                    DB::table('leads')->where('id', $row->id)->update($update);
                }
            }
        });
    }

    public function down(): void
    {
        DB::table('leads')->select(['id', ...self::COLUMNS])->orderBy('id')->chunkById(200, function ($rows) {
            foreach ($rows as $row) {
                $update = [];
                foreach (self::COLUMNS as $column) {
                    $value = $row->{$column};
                    if ($value !== null && $value !== '' && $this->isEncrypted($value)) {
                        $update[$column] = Crypt::decryptString($value);
                    }
                }
                if ($update) {
                    DB::table('leads')->where('id', $row->id)->update($update);
                }
            }
        });

        Schema::table('leads', function (Blueprint $table) {
            foreach (self::COLUMNS as $column) {
                $table->string($column, 100)->nullable()->change();
            }
        });
    }

    private function isEncrypted(string $value): bool
    {
        try {
            Crypt::decryptString($value);

            return true;
        } catch (DecryptException) {
            return false;
        }
    }
};
