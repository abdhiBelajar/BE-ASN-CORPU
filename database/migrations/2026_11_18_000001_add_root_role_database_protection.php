<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Sanitasi data: Kembalikan pengguna non-root yang terlanjur diset memiliki peran 'root'
        DB::statement("UPDATE pengguna SET peran = 'peserta' WHERE peran = 'root' AND LOWER(nip) <> 'root'");
        DB::statement("DELETE FROM pengguna_peran WHERE peran = 'root' AND pengguna_id NOT IN (SELECT pengguna_id FROM pengguna WHERE LOWER(nip) = 'root')");

        $driver = DB::getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'])) {
            // Trigger 1: Cegah INSERT pengguna dengan peran 'root' jika NIP bukan 'root'
            DB::unprepared("
                CREATE TRIGGER trg_pengguna_protect_root_insert
                BEFORE INSERT ON pengguna
                FOR EACH ROW
                BEGIN
                    IF NEW.peran = 'root' AND LOWER(NEW.nip) <> 'root' THEN
                        SIGNAL SQLSTATE '45000'
                        SET MESSAGE_TEXT = 'Pelanggaran Keamanan: Peran root hanya diperbolehkan untuk akun sistem dengan NIP root';
                    END IF;
                END
            ");

            // Trigger 2: Cegah UPDATE peran menjadi 'root' jika NIP bukan 'root'
            DB::unprepared("
                CREATE TRIGGER trg_pengguna_protect_root_update
                BEFORE UPDATE ON pengguna
                FOR EACH ROW
                BEGIN
                    IF NEW.peran = 'root' AND LOWER(NEW.nip) <> 'root' THEN
                        SIGNAL SQLSTATE '45000'
                        SET MESSAGE_TEXT = 'Pelanggaran Keamanan: Peran root hanya diperbolehkan untuk akun sistem dengan NIP root';
                    END IF;
                    IF LOWER(OLD.nip) = 'root' AND LOWER(NEW.nip) <> 'root' THEN
                        SIGNAL SQLSTATE '45000'
                        SET MESSAGE_TEXT = 'Pelanggaran Keamanan: NIP akun root dilindungi dan tidak dapat diubah';
                    END IF;
                END
            ");

            // Trigger 3: Cegah INSERT ke tabel pivot pengguna_peran dengan peran 'root' jika NIP bukan 'root'
            DB::unprepared("
                CREATE TRIGGER trg_pengguna_peran_protect_root_insert
                BEFORE INSERT ON pengguna_peran
                FOR EACH ROW
                BEGIN
                    DECLARE v_nip VARCHAR(20);
                    IF NEW.peran = 'root' THEN
                        SELECT LOWER(nip) INTO v_nip FROM pengguna WHERE pengguna_id = NEW.pengguna_id LIMIT 1;
                        IF v_nip IS NULL OR v_nip <> 'root' THEN
                            SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'Pelanggaran Keamanan: Peran root di tabel pivot hanya diperbolehkan untuk akun dengan NIP root';
                        END IF;
                    END IF;
                END
            ");

            // Trigger 4: Cegah UPDATE ke tabel pivot pengguna_peran dengan peran 'root' jika NIP bukan 'root'
            DB::unprepared("
                CREATE TRIGGER trg_pengguna_peran_protect_root_update
                BEFORE UPDATE ON pengguna_peran
                FOR EACH ROW
                BEGIN
                    DECLARE v_nip VARCHAR(20);
                    IF NEW.peran = 'root' THEN
                        SELECT LOWER(nip) INTO v_nip FROM pengguna WHERE pengguna_id = NEW.pengguna_id LIMIT 1;
                        IF v_nip IS NULL OR v_nip <> 'root' THEN
                            SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'Pelanggaran Keamanan: Peran root di tabel pivot hanya diperbolehkan untuk akun dengan NIP root';
                        END IF;
                    END IF;
                END
            ");
        } elseif ($driver === 'sqlite') {
            DB::unprepared("
                CREATE TRIGGER IF NOT EXISTS trg_pengguna_protect_root_insert
                BEFORE INSERT ON pengguna
                FOR EACH ROW
                WHEN NEW.peran = 'root' AND LOWER(NEW.nip) != 'root'
                BEGIN
                    SELECT RAISE(ABORT, 'Pelanggaran Keamanan: Peran root hanya diperbolehkan untuk akun sistem dengan NIP root');
                END;
            ");

            DB::unprepared("
                CREATE TRIGGER IF NOT EXISTS trg_pengguna_protect_root_update
                BEFORE UPDATE ON pengguna
                FOR EACH ROW
                WHEN NEW.peran = 'root' AND LOWER(NEW.nip) != 'root'
                BEGIN
                    SELECT RAISE(ABORT, 'Pelanggaran Keamanan: Peran root hanya diperbolehkan untuk akun sistem dengan NIP root');
                END;
            ");

            DB::unprepared("
                CREATE TRIGGER IF NOT EXISTS trg_pengguna_protect_root_nip_update
                BEFORE UPDATE ON pengguna
                FOR EACH ROW
                WHEN LOWER(OLD.nip) = 'root' AND LOWER(NEW.nip) != 'root'
                BEGIN
                    SELECT RAISE(ABORT, 'Pelanggaran Keamanan: NIP akun root dilindungi dan tidak dapat diubah');
                END;
            ");

            DB::unprepared("
                CREATE TRIGGER IF NOT EXISTS trg_pengguna_peran_protect_root_insert
                BEFORE INSERT ON pengguna_peran
                FOR EACH ROW
                WHEN NEW.peran = 'root' AND (SELECT LOWER(nip) FROM pengguna WHERE pengguna_id = NEW.pengguna_id) != 'root'
                BEGIN
                    SELECT RAISE(ABORT, 'Pelanggaran Keamanan: Peran root di tabel pivot hanya diperbolehkan untuk akun dengan NIP root');
                END;
            ");

            DB::unprepared("
                CREATE TRIGGER IF NOT EXISTS trg_pengguna_peran_protect_root_update
                BEFORE UPDATE ON pengguna_peran
                FOR EACH ROW
                WHEN NEW.peran = 'root' AND (SELECT LOWER(nip) FROM pengguna WHERE pengguna_id = NEW.pengguna_id) != 'root'
                BEGIN
                    SELECT RAISE(ABORT, 'Pelanggaran Keamanan: Peran root di tabel pivot hanya diperbolehkan untuk akun dengan NIP root');
                END;
            ");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $driver = DB::getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'])) {
            DB::unprepared("DROP TRIGGER IF EXISTS trg_pengguna_protect_root_insert");
            DB::unprepared("DROP TRIGGER IF EXISTS trg_pengguna_protect_root_update");
            DB::unprepared("DROP TRIGGER IF EXISTS trg_pengguna_peran_protect_root_insert");
            DB::unprepared("DROP TRIGGER IF EXISTS trg_pengguna_peran_protect_root_update");
        } elseif ($driver === 'sqlite') {
            DB::unprepared("DROP TRIGGER IF EXISTS trg_pengguna_protect_root_insert");
            DB::unprepared("DROP TRIGGER IF EXISTS trg_pengguna_protect_root_update");
            DB::unprepared("DROP TRIGGER IF EXISTS trg_pengguna_protect_root_nip_update");
            DB::unprepared("DROP TRIGGER IF EXISTS trg_pengguna_peran_protect_root_insert");
            DB::unprepared("DROP TRIGGER IF EXISTS trg_pengguna_peran_protect_root_update");
        }
    }
};
