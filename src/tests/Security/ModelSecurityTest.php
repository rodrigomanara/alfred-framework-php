<?php

namespace Albert\Tests\Security;

use Albert\App\Core\Database\Model;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Throwable;

class PentestUser extends Model
{
    protected static string $table = 'users';

    protected static array $fillable = ['name', 'password'];

    protected static array $hidden = ['password'];
}

/** Opted out of mass-assignment protection: identifier quoting is the only defence left. */
class PentestOpenUser extends Model
{
    protected static string $table = 'users';

    protected static array $guarded = [];
}

/** A model that declares nothing: must be safe by default. */
class PentestUnconfiguredUser extends Model
{
    protected static string $table = 'users';
}

/**
 * Pen-test suite for the Active Record layer, against an in-memory SQLite DB.
 * Each test asserts the SECURE behaviour; a failing test is a finding.
 */
#[Group('security')]
class ModelSecurityTest extends TestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement(
            'CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, password TEXT, is_admin INTEGER DEFAULT 0)'
        );
        $this->db->insert('users', ['name' => 'alice', 'password' => 'alice-hash', 'is_admin' => 1]);
        $this->db->insert('users', ['name' => 'bob', 'password' => 'bob-hash', 'is_admin' => 0]);

        Model::setConnection($this->db);
    }

    public function test_where_value_is_bound_not_interpolated(): void
    {
        $this->assertSame([], PentestUser::where('name', "' OR '1'='1"));
        $this->assertSame([], PentestUser::where('name', "x' UNION SELECT 1,2,3,4 --"));
    }

    public function test_find_id_is_bound_not_interpolated(): void
    {
        $this->assertNull(PentestUser::find('0 OR 1=1'));
    }

    public function test_where_column_name_cannot_inject_sql(): void
    {
        // e.g. a controller doing User::where($request->query->get('sort', 'name'), $value)
        try {
            $rows = PentestUser::where('1=1 OR name', 'nobody');
        } catch (Throwable) {
            $rows = [];
        }

        $this->assertCount(0, $rows, 'Column argument is concatenated into SQL: dumped every user');
    }

    public function test_where_column_name_cannot_exfiltrate_other_columns(): void
    {
        try {
            $rows = PentestUser::where("name = 'bob' AND substr(password,1,3) = 'bob' AND 'a'", 'a');
        } catch (Throwable) {
            $rows = [];
        }

        $this->assertCount(0, $rows, 'Blind SQLi via column name: password bytes can be probed');
    }

    public function test_create_does_not_allow_mass_assignment_of_privileged_columns(): void
    {
        // e.g. PentestUser::create($request->request->all()) from a sign-up form
        $user = PentestUser::create(['name' => 'mallory', 'password' => 'x', 'is_admin' => 1]);

        $this->assertNotEquals(1, $user->is_admin, 'Mass assignment: sign-up payload set is_admin=1');
    }

    public function test_models_without_fillable_reject_mass_assignment_by_default(): void
    {
        try {
            PentestUnconfiguredUser::create(['name' => 'mallory', 'is_admin' => 1]);
        } catch (Throwable) {
            // refusing outright is the secure outcome
        }

        $this->assertSame([], PentestUser::where('name', 'mallory'));
        $this->assertSame([], (new PentestUnconfiguredUser(['is_admin' => 1]))->attributes);
    }

    public function test_where_rejects_invalid_column_names_loudly(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PentestUser::where('name; DROP TABLE users', 'x');
    }

    public function test_normal_crud_still_works(): void
    {
        $user = PentestUser::create(['name' => 'carol', 'password' => 'carol-hash']);
        $this->assertSame('carol', $user->name);

        $user->name = 'caroline';
        $user->save();
        $this->assertSame('caroline', PentestUser::find($user->id)->name);
        $this->assertCount(1, PentestUser::where('name', 'caroline'));

        $user->delete();
        $this->assertNull(PentestUser::find($user->id));
        $this->assertCount(2, PentestUser::all());
    }

    public function test_create_attribute_keys_cannot_inject_sql(): void
    {
        $evilKey = "name, is_admin) VALUES (?, 1) --";

        try {
            PentestOpenUser::create([$evilKey => 'eve']);
        } catch (Throwable) {
            // a rejection is the secure outcome
        }

        $eve = PentestUser::where('name', 'eve');
        $this->assertTrue(
            $eve === [] || (int) $eve[0]->is_admin === 0,
            'Column-name injection in INSERT keys created an admin'
        );
    }

    public function test_save_attribute_keys_cannot_inject_sql(): void
    {
        $bob = PentestUser::find(2);
        $bob->attributes = ['id' => 2, 'is_admin = 1, name' => 'bob'];

        try {
            $bob->save();
        } catch (Throwable) {
            // a rejection is the secure outcome
        }

        $this->assertSame(0, (int) PentestUser::find(2)->is_admin, 'Column-name injection in UPDATE escalated bob');
    }

    public function test_serialised_model_does_not_leak_password_column(): void
    {
        $json = json_encode(PentestUser::find(1));

        $this->assertStringNotContainsString('alice-hash', (string) $json, 'Model exposes password when serialised');
    }
}
