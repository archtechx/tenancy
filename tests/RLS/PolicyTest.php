<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Stancl\Tenancy\Tests\Etc\Tenant;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Stancl\Tenancy\Events\TenancyEnded;
use Illuminate\Database\Schema\Blueprint;
use Stancl\Tenancy\Tests\RLS\Etc\Article;
use Stancl\Tenancy\Events\TenancyInitialized;
use Stancl\Tenancy\Listeners\BootstrapTenancy;
use Stancl\Tenancy\Listeners\RevertToCentralContext;
use Stancl\Tenancy\Commands\CreateUserWithRLSPolicies;
use Stancl\Tenancy\RLS\Exceptions\RLSPolicyNameTooLongException;
use Stancl\Tenancy\RLS\PolicyManagers\TableRLSManager;
use Stancl\Tenancy\RLS\PolicyManagers\TraitRLSManager;
use Stancl\Tenancy\Bootstrappers\PostgresRLSBootstrapper;
use Stancl\Tenancy\Tenancy;
use function Stancl\Tenancy\Tests\pest;

beforeEach(function () {
    CreateUserWithRLSPolicies::$forceRls = true;
    CreateUserWithRLSPolicies::$disableRlsOnTablesWithoutPolicies = true;
    TraitRLSManager::$excludedModels = [Article::class];
    TraitRLSManager::$modelDirectories = [__DIR__ . '/Etc'];

    Event::listen(TenancyInitialized::class, BootstrapTenancy::class);
    Event::listen(TenancyEnded::class, RevertToCentralContext::class);

    DB::purge($centralConnection = config('tenancy.database.central_connection'));
    config(['database.connections.' . $centralConnection => config('database.connections.pgsql')]);
    config(['tenancy.models.tenant_key_column' => 'tenant_id']);
    config(['tenancy.models.tenant' => Tenant::class]);
    config(['tenancy.bootstrappers' => [PostgresRLSBootstrapper::class]]);
    config(['tenancy.rls.user' => [
        'username' => 'username',
        'password' => 'password',
    ]]);

    // Turn implicit RLS scoping on
    TraitRLSManager::$implicitRLS = true;

    pest()->artisan('migrate:fresh', [
        '--force' => true,
        '--path' => __DIR__ . '/../../assets/migrations',
        '--realpath' => true,
    ]);

    Schema::create('authors', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('tenant_id');

        $table->foreign('tenant_id')->comment('rls')->references('id')->on('tenants')->onUpdate('cascade')->onDelete('cascade');
        $table->timestamps();
    });

    Schema::create('posts', function (Blueprint $table) {
        $table->id();
        $table->string('text');

        // Multiple foreign keys to test if the table manager generates the paths correctly

        // Leads to the tenants table
        $table->string('tenant_id')->nullable();
        $table->foreign('tenant_id')->comment('rls')->references('id')->on('tenants')->onUpdate('cascade')->onDelete('cascade');

        // Leads to the tenants table – shortest path (because the tenant key column is nullable – excluded when choosing the shortest path)
        $table->foreignId('author_id')->comment('rls')->constrained('authors');

        $table->timestamps();
    });

    Schema::create('comments', function (Blueprint $table) {
        $table->id();
        $table->string('text');
        $table->foreignId('post_id')->comment('rls')->constrained('posts')->onUpdate('cascade')->onDelete('cascade');

        $table->timestamps();
    });
});

afterEach(function () {
    CreateUserWithRLSPolicies::$forceRls = true;
    CreateUserWithRLSPolicies::$disableRlsOnTablesWithoutPolicies = true;
    TraitRLSManager::$implicitRLS = false;
    TraitRLSManager::$modelDirectories = ['app/Models'];
    TraitRLSManager::$excludedModels = [];
});

// Regression test for https://github.com/archtechx/tenancy/pull/1280
test('rls command doesnt fail when a view is in the database', function (string $manager) {
    DB::statement("
        CREATE VIEW post_comments AS
        SELECT
            comments.id AS comment_id,
            posts.id AS post_id
        FROM comments
        INNER JOIN posts
            ON posts.id = comments.post_id
    ");

    // Inherit RLS rules from joined tables
    DB::statement("ALTER VIEW post_comments SET (security_invoker = on)");

    config(['tenancy.rls.manager' => $manager]);

    // throws an exception without the patch
    pest()->artisan('tenants:rls');
})->with([
    TableRLSManager::class,
    TraitRLSManager::class,
])->throwsNoExceptions();

test('rls command doesnt fail when a table has no primary key', function () {
    // Previously, the command looked up the primary key column of each table
    // to grant the RLS user the REFERENCES privilege on it, which failed here
    Schema::create('foo', fn (Blueprint $table) => $table->string('value'));

    pest()->artisan('tenants:rls')->assertSuccessful();

    $hasPrivilege = fn (string $table, string $privilege) => DB::selectOne(
        'SELECT has_table_privilege(?, ?, ?) AS granted',
        [config('tenancy.rls.user.username'), $table, $privilege],
    )->granted;

    expect($hasPrivilege('foo', 'SELECT'))->toBeTrue();
    expect($hasPrivilege('authors', 'REFERENCES'))->toBeTrue();
});

test('postgres user gets created using the rls command', function(string $manager) {
    config(['tenancy.rls.manager' => $manager]);

    pest()->artisan('tenants:rls');

    $name = config('tenancy.rls.user.username');

    expect(count(DB::select("SELECT usename FROM pg_user WHERE usename = '$name'")))->toBe(1);
})->with([
    TableRLSManager::class,
    TraitRLSManager::class,
]);

test('rls command creates rls policies only for tables that do not have them', function (string $manager) {
    config(['tenancy.rls.manager' => $manager]);

    // Posts + comments (2 tables) with trait manager (authors doesn't have a model with the relevant trait)
    // Posts + comments + authors (3 tables) with table manager
    $tableCount = $manager === TraitRLSManager::class ? 2 : 3;

    $policyCount = fn () => count(DB::select('SELECT * FROM pg_policies'));
    expect($policyCount())->toBe(0);

    pest()->artisan('tenants:rls');
    expect($policyCount())->toBe($tableCount);

    $policies = DB::select('SELECT * FROM pg_policies');

    DB::statement("DROP POLICY {$policies[0]->policyname} ON {$policies[0]->tablename}");
    expect($policyCount())->toBe($tableCount - 1); // one deleted

    pest()->artisan('tenants:rls');

    // back to original count
    expect($policyCount())->toBe($tableCount);
    expect(DB::select('SELECT * FROM pg_policies'))->toHaveCount(count($policies));
})->with([
    TableRLSManager::class,
    TraitRLSManager::class,
]);

test('rls command recreates outdated policies', function (string $manager) {
    config(['tenancy.rls.manager' => $manager]);

    // "test" being an outdated hash
    DB::statement('CREATE POLICY posts_rls_policy_test ON posts');

    pest()->artisan('tenants:rls');

    expect(DB::selectOne("SELECT policyname FROM pg_policies WHERE tablename = 'posts'")->policyname)
        ->toStartWith('posts_rls_policy_')
        ->not()->toBe('posts_rls_policy_test');
})->with([
    TableRLSManager::class,
    TraitRLSManager::class,
]);

test('rls command recreates policies if the force option is passed', function (string $manager) {
    config(['tenancy.rls.manager' => $manager]);

    /** @var CreateUserWithRLSPolicies $policyCreationCommand */
    $policyCreationCommand = app(CreateUserWithRLSPolicies::class);

    $hash = $policyCreationCommand->hashPolicy(app(config('tenancy.rls.manager'))->generateQueries()['posts'])[0];
    $policyNameWithHash = "posts_rls_policy_{$hash}";

    DB::enableQueryLog();
    DB::statement($policyCreationQuery = "CREATE POLICY {$policyNameWithHash} ON posts");

    pest()->artisan('tenants:rls --force');

    $postsPolicyCreationQueries = collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(fn (string $query) => str($query)->contains($policyCreationQuery));

    expect($postsPolicyCreationQueries)->toHaveCount(2);
})->with([
    TableRLSManager::class,
    TraitRLSManager::class,
]);

test('rls command throws an exception when a policy name would be truncated by postgres', function () {
    config(['tenancy.rls.manager' => TableRLSManager::class]);

    $createScopedTable = fn (string $name) => Schema::create($name, function (Blueprint $table) {
        $table->id();
        $table->string('tenant_id');
        $table->foreign('tenant_id')->references('id')->on('tenants');
    });

    $policyCount = fn () => count(DB::select('SELECT 1 FROM pg_policies'));

    // Establish initial policy count
    pest()->artisan('tenants:rls');
    expect($policyCount())->toBe(3);

    // The policy name of a 45-character table is exactly 63 bytes long, the longest identifier Postgres allows
    $createScopedTable($longestTable = str_repeat('a', 45));

    pest()->artisan('tenants:rls');
    expect($policyCount())->toBe(4);

    pest()->artisan('tenants:rls')->expectsOutputToContain("Table '{$longestTable}' already has an up to date RLS policy.");
    expect($policyCount())->toBe(4);

    $createScopedTable($tooLongTable = str_repeat('a', 46));

    // A zombie policy that tenants:rls would drop before creating the policies.
    // The purpose of this is to check that tenants:rls doesn't reach the cleanup
    // logic when it gets aborted early by the too long table name case
    DB::statement('CREATE POLICY tenants_rls_policy_abc123 ON tenants USING (true)');
    expect($policyCount())->toBe(5);

    expect(fn () => pest()->artisan('tenants:rls')->run())->toThrow(
        RLSPolicyNameTooLongException::class,
        "The RLS policy name for table '{$tooLongTable}' would be longer than 63 bytes",
    );

    // The exception is thrown before any policies are changed
    expect($policyCount())->toBe(5);
});

test('dropRLSPolicies only drops RLS policies', function () {
    DB::statement('CREATE POLICY "comments_dummy_rls_policy" ON comments USING (true)');
    DB::statement('CREATE POLICY "comments_foo_policy" ON comments USING (true)'); // non-RLS policy

    $policyCount = fn () => count(DB::select("SELECT policyname FROM pg_policies WHERE tablename = 'comments'"));

    expect($policyCount())->toBe(2);

    $removed = Tenancy::dropRLSPolicies('comments');

    expect($removed)->toBe(1);

    // Only the non-RLS policy remains
    expect($policyCount())->toBe(1);
});

test('queries will stop working when the tenant session variable is not set', function(string $manager, bool $forceRls) {
    CreateUserWithRLSPolicies::$forceRls = $forceRls;

    config(['tenancy.rls.manager' => $manager]);

    $sessionVariableName = config('tenancy.rls.session_variable_name');

    $tenant = Tenant::create();

    pest()->artisan('tenants:rls');

    tenancy()->initialize($tenant);

    // The session variable is set correctly
    // Creating a record for the current tenant should work
    $authorId = DB::selectOne(<<<SQL
        INSERT INTO authors (name, tenant_id)
        VALUES ('author1', ?)
        RETURNING id
    SQL, [$tenant->id])->id;

    expect(fn () => DB::insert(<<<SQL
        INSERT INTO posts (text, tenant_id, author_id)
        VALUES ('post1', ?, ?)
    SQL, [$tenant->id, $authorId]))->not()->toThrow(Exception::class);

    DB::statement("RESET {$sessionVariableName}");

    // Throws RLS violation exception
    // The session variable is not set to the current tenant key
    expect(fn () => DB::insert(<<<SQL
        INSERT INTO posts (text, tenant_id, author_id)
        VALUES ('post2', ?, ?)
    SQL, [$tenant->id, $authorId]))->toThrow(QueryException::class);
})->with([TableRLSManager::class, TraitRLSManager::class])->with([true, false]);

test('rls user can access tables that do not have rls policies', function (string $manager) {
    config(['tenancy.rls.manager' => $manager]);

    // Not related to the tenants table, e.g. data shared by all tenants
    Schema::create('settings', function (Blueprint $table) {
        $table->id();
        $table->string('value');
    });

    DB::table('settings')->insert(['value' => 'foo']);

    $tenant = Tenant::create();

    pest()->artisan('tenants:rls');

    expect(DB::select("SELECT tablename FROM pg_policies WHERE tablename = 'settings'"))->toBeEmpty();

    tenancy()->initialize($tenant);

    expect(DB::selectOne('SELECT current_user AS name')->name)->toBe(config('tenancy.rls.user.username'));

    // Tables without policies are accessible in full from the tenant context
    expect(DB::table('settings')->pluck('value')->all())->toBe(['foo']);

    DB::table('settings')->update(['value' => 'bar']);

    tenancy()->end();

    expect(DB::table('settings')->pluck('value')->all())->toBe(['bar']);
})->with([
    TableRLSManager::class,
    TraitRLSManager::class,
]);

// Regression test for https://github.com/archtechx/tenancy/issues/1524
test('tenant connection uses the rls user credentials when the central connection has a url', function () {
    // Credentials in the URL take precedence over the username and password keys. Previously, the URL
    // got copied to the tenant connection, so the tenant connection used the central user's credentials.
    config(['database.connections.central.url' => 'pgsql://root:password@postgres:5432/main']);
    DB::purge('central');

    $tenant = Tenant::create();

    pest()->artisan('tenants:rls');

    tenancy()->initialize($tenant);

    expect(DB::selectOne('SELECT current_user AS name')->name)->toBe(config('tenancy.rls.user.username'));

    tenancy()->end();

    expect(DB::selectOne('SELECT current_user AS name')->name)->toBe('root');
});

// Laravel merges the read, write and direct (pooled Postgres) configs over the top-level connection config when connecting.
// Previously, credentials in these configs were used instead of the RLS user's credentials.
test('tenant connection uses the rls user credentials when the central connection has read, write and direct configs with credentials', function () {
    $credentials = ['username' => 'root', 'password' => 'password'];

    config([
        // A list of read configs, one of which gets picked randomly
        'database.connections.central.read' => [$credentials, $credentials],
        'database.connections.central.write' => $credentials,
        'database.connections.central.direct' => $credentials,
    ]);
    DB::purge('central');

    $tenant = Tenant::create();

    pest()->artisan('tenants:rls');

    tenancy()->initialize($tenant);

    $rlsUser = config('tenancy.rls.user.username');

    // todo@release if we drop Laravel 12 support, remove this check (Laravel 12 doesn't have direct connections)
    $hasDirectConnections = method_exists(DB::connection(), 'hasDirectConnection');

    expect(DB::connection('tenant::read')->selectOne('SELECT current_user AS name')->name)->toBe($rlsUser);
    expect(DB::connection('tenant::write')->selectOne('SELECT current_user AS name')->name)->toBe($rlsUser);

    if ($hasDirectConnections) {
        expect(DB::connection('tenant::direct')->selectOne('SELECT current_user AS name')->name)->toBe($rlsUser);
    }

    tenancy()->end();

    if ($hasDirectConnections) {
        expect(DB::connection('central::direct')->selectOne('SELECT current_user AS name')->name)->toBe('root');
    }
});

test('rls scopes queries that use the read connection', function (bool $sticky) {
    config([
        // The read connection connects to the same server, the application name tells the sessions apart
        'database.connections.central.read' => ['application_name' => 'replica'],
        'database.connections.central.write' => [],
        'database.connections.central.sticky' => $sticky,
    ]);
    DB::purge('central');

    $tenant1 = Tenant::create();
    $tenant2 = Tenant::create();

    foreach ([$tenant1, $tenant2] as $tenant) {
        DB::table('authors')->insert(['name' => "{$tenant->id} author", 'tenant_id' => $tenant->id]);
    }

    pest()->artisan('tenants:rls');

    $authors = fn () => array_map(fn (object $row) => (array) $row, DB::select(
        "SELECT name, current_setting('application_name') AS application_name FROM authors"
    ));

    tenancy()->initialize($tenant1);

    expect($authors())->toBe([['name' => "{$tenant1->id} author", 'application_name' => 'replica']]);

    // The write connection doesn't get opened by reads
    expect(DB::connection()->getRawPdo())->toBeInstanceOf(Closure::class);

    tenancy()->initialize($tenant2);

    expect($authors())->toBe([['name' => "{$tenant2->id} author", 'application_name' => 'replica']]);
})->with([
    'sticky' => true,
    'not sticky' => false,
]);

// This just tests that the logic setting the session variable properly uses parameters
test('rls scopes queries for tenants whose key contains sql', function () {
    $tenant = Tenant::create();
    DB::table('authors')->insert(['name' => 'author', 'tenant_id' => $tenant->id]);

    $sessionVariableName = config('tenancy.rls.session_variable_name');
    $otherTenant = Tenant::create(['id' => "foo'; SET {$sessionVariableName} = '{$tenant->id}'; --"]);

    pest()->artisan('tenants:rls');

    tenancy()->initialize($otherTenant);

    expect(DB::table('authors')->count())->toBe(0);
});

test('tenancy can be ended after the tenant connection was lost', function () {
    $tenant = Tenant::create();

    pest()->artisan('tenants:rls');

    tenancy()->initialize($tenant);

    $pid = DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
    DB::connection('central')->select('SELECT pg_terminate_backend(?)', [$pid]);

    tenancy()->end();

    expect(tenancy()->initialized)->toBeFalse();
    expect(DB::getDefaultConnection())->toBe('central');
});

// Known limitation: tenant::read and tenant::write are separate connections, the session variable is only set on the tenant connection
test('queries scoped by rls fail on the tenant::read and tenant::write connections', function () {
    $tenant = Tenant::create();

    pest()->artisan('tenants:rls');

    tenancy()->initialize($tenant);

    // 'tenant' connection itself works
    expect(DB::connection('tenant')->table('authors')->count())->toBe(0);

    // But '::read' and '::write' connections don't
    expect(fn () => DB::connection('tenant::read')->table('authors')->count())->toThrow(QueryException::class, 'unrecognized configuration parameter');
    expect(fn () => DB::connection('tenant::write')->table('authors')->count())->toThrow(QueryException::class, 'unrecognized configuration parameter');
});

// Known limitation: reconnecting replaces the tenant connection's PDOs with ones that don't have the session variable set
test('queries scoped by rls fail after reconnecting the tenant connection', function () {
    $tenant = Tenant::create();

    pest()->artisan('tenants:rls');

    tenancy()->initialize($tenant);

    expect(DB::table('authors')->count())->toBe(0);

    DB::reconnect();

    expect(fn () => DB::table('authors')->count())->toThrow(QueryException::class, 'unrecognized configuration parameter');
});

test('foreign key actions on tables without rls policies affect rows of all tenants', function (string $manager) {
    config(['tenancy.rls.manager' => $manager]);

    // Data shared by all tenants, not related to the tenants table
    Schema::create('categories', function (Blueprint $table) {
        $table->id();
        $table->string('name');
    });

    // Posts are scoped to tenants, and reference a shared category
    Schema::table('posts', function (Blueprint $table) {
        $table->foreignId('category_id')->nullable()->constrained('categories')->cascadeOnDelete();
    });

    $categoryId = DB::table('categories')->insertGetId(['name' => 'news']);

    $tenant1 = Tenant::create();
    $tenant2 = Tenant::create();

    foreach ([$tenant1, $tenant2] as $tenant) {
        DB::table('posts')->insert([
            'text' => "{$tenant->id} post",
            'tenant_id' => $tenant->id,
            'author_id' => DB::table('authors')->insertGetId(['name' => 'author', 'tenant_id' => $tenant->id]),
            'category_id' => $categoryId,
        ]);
    }

    pest()->artisan('tenants:rls');

    expect(DB::select("SELECT tablename FROM pg_policies WHERE tablename = 'categories'"))->toBeEmpty();

    tenancy()->initialize($tenant1);

    // Posts are scoped, so tenant1 only sees its own post
    expect(DB::table('posts')->pluck('text')->all())->toBe(["{$tenant1->id} post"]);

    // Deleting a shared category from the tenant context isn't scoped by RLS, and neither is the
    // ON DELETE CASCADE it triggers -- Postgres doesn't apply RLS to foreign key actions
    DB::table('categories')->where('id', $categoryId)->delete();

    tenancy()->initialize($tenant2);

    // tenant2's post was deleted too
    expect(DB::table('posts')->count())->toBe(0);

    tenancy()->end();

    expect(DB::table('posts')->count())->toBe(0);
})->with([
    TableRLSManager::class,
    TraitRLSManager::class,
]);

test('rls user cannot truncate tables or create triggers', function (string $manager) {
    config(['tenancy.rls.manager' => $manager]);

    $tenant1 = Tenant::create();
    $tenant2 = Tenant::create();

    // Run the command twice to make sure the permissions don't get granted again on subsequent runs
    pest()->artisan('tenants:rls');
    pest()->artisan('tenants:rls');

    tenancy()->initialize($tenant2);
    DB::insert("INSERT INTO authors (name, tenant_id) VALUES ('author', ?)", [$tenant2->id]);

    tenancy()->initialize($tenant1);

    // TRUNCATE isn't subject to RLS policies, so it'd delete other tenants' records too
    expect(fn () => DB::statement('TRUNCATE authors CASCADE'))->toThrow(QueryException::class, 'permission denied');

    // Triggers run with the privileges of whoever modifies the table, e.g. the central user
    expect(fn () => DB::statement('CREATE TRIGGER foo BEFORE UPDATE ON authors FOR EACH ROW EXECUTE FUNCTION suppress_redundant_updates_trigger()'))
        ->toThrow(QueryException::class, 'permission denied');

    tenancy()->initialize($tenant2);

    expect(DB::select('SELECT * FROM authors'))->toHaveCount(1);
})->with([
    TableRLSManager::class,
    TraitRLSManager::class,
]);

test('rls command with the force option updates the forced state of rls on tables when forceRls changes', function (string $manager) {
    config(['tenancy.rls.manager' => $manager]);

    $rlsState = fn () => array_map(
        fn (string $table) => (array) DB::selectOne('SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE oid = ?::regclass', [$table]),
        array_keys(app($manager)->generateQueries()),
    );

    pest()->artisan('tenants:rls');

    expect($rlsState())->each->toBe(['relrowsecurity' => true, 'relforcerowsecurity' => true]);

    // The policies are up to date, so the force option is needed to un-force the tables
    CreateUserWithRLSPolicies::$forceRls = false;
    pest()->artisan('tenants:rls', ['--force' => true]);

    expect($rlsState())->each->toBe(['relrowsecurity' => true, 'relforcerowsecurity' => false]);

    // Enabling forceRls again should force the tables again
    CreateUserWithRLSPolicies::$forceRls = true;
    pest()->artisan('tenants:rls', ['--force' => true]);

    expect($rlsState())->each->toBe(['relrowsecurity' => true, 'relforcerowsecurity' => true]);
})->with([
    TableRLSManager::class,
    TraitRLSManager::class,
]);

// todo@rls handle quoting everywhere else as well
test('rls command disables rls on unscoped tables left without policies', function () {
    Schema::create('foo', fn (Blueprint $table) => $table->id());
    Schema::create('bar', fn (Blueprint $table) => $table->id());
    DB::statement('CREATE TABLE "AuditLog" (id int PRIMARY KEY)'); // Name that needs quoting
    DB::table('foo')->insert([['id' => 1], ['id' => 2]]);
    DB::table('bar')->insert([['id' => 1], ['id' => 2]]);

    // These tables aren't related to the tenants table, so the *_rls_policy_* policies are zombies
    DB::statement('CREATE POLICY foo_rls_policy_abc123 ON foo USING (true)');
    DB::statement('CREATE POLICY bar_rls_policy_abc123 ON bar USING (true)');
    DB::statement('CREATE POLICY bar_custom_policy ON bar USING (id = 1)');

    foreach (['foo', 'bar', '"AuditLog"'] as $table) {
        DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY, FORCE ROW LEVEL SECURITY");
    }

    $rlsState = fn (string $table) => (array) DB::selectOne('SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE oid = ?::regclass', [$table]);
    $policyCount = fn () => count(DB::select("SELECT 1 FROM pg_policies WHERE tablename IN ('foo', 'bar')"));

    expect($policyCount())->toBe(3);

    $tenant = Tenant::create();
    pest()->artisan('tenants:rls');

    // The zombie policies are dropped, RLS gets disabled on tables without policies, bar still has the user-defined policy
    expect($policyCount())->toBe(1);
    expect($rlsState('foo'))->toBe(['relrowsecurity' => false, 'relforcerowsecurity' => false]);
    expect($rlsState('"AuditLog"'))->toBe(['relrowsecurity' => false, 'relforcerowsecurity' => false]);
    expect($rlsState('bar'))->toBe(['relrowsecurity' => true, 'relforcerowsecurity' => true]);

    tenancy()->initialize($tenant);

    // With RLS left enabled and no policies, the RLS user would see no rows
    expect(DB::table('foo')->count())->toBe(2);

    // The user-defined policy still applies
    expect(DB::table('bar')->pluck('id')->all())->toBe([1]);
});

test('rls command disables rls on tables that stopped being scoped after their policies were dropped', function () {
    config(['tenancy.rls.manager' => TableRLSManager::class]);

    $tenant = Tenant::create();
    $otherTenant = Tenant::create();
    $authorId = DB::table('authors')->insertGetId(['name' => 'author', 'tenant_id' => $tenant->id]);
    $postId = DB::table('posts')->insertGetId(['text' => 'post', 'author_id' => $authorId]);
    DB::table('comments')->insert(['text' => 'comment', 'post_id' => $postId]);

    $rlsState = fn () => (array) DB::selectOne("SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE oid = 'comments'::regclass");
    $comments = fn (Tenant $tenant) => tenancy()->run($tenant, fn () => DB::table('comments')->count());

    pest()->artisan('tenants:rls');

    // comments are scoped, so only the tenant that owns the comment can see it
    expect($rlsState())->toBe(['relrowsecurity' => true, 'relforcerowsecurity' => true]);
    expect($comments($tenant))->toBe(1);
    expect($comments($otherTenant))->toBe(0);

    // Stop scoping comments the way a migration would
    Tenancy::dropRLSPolicies('comments');
    Schema::table('comments', fn (Blueprint $table) => $table->unsignedBigInteger('post_id')->comment('no-rls')->change());

    // With $disableRlsOnTablesWithoutPolicies off, RLS stays enabled with no policies, so even the owner can't see the comment
    CreateUserWithRLSPolicies::$disableRlsOnTablesWithoutPolicies = false;
    pest()->artisan('tenants:rls');

    expect($rlsState())->toBe(['relrowsecurity' => true, 'relforcerowsecurity' => true]);
    expect($comments($tenant))->toBe(0);

    CreateUserWithRLSPolicies::$disableRlsOnTablesWithoutPolicies = true;
    pest()->artisan('tenants:rls');

    // comments aren't scoped anymore, so any tenant can see the comment
    expect($rlsState())->toBe(['relrowsecurity' => false, 'relforcerowsecurity' => false]);
    expect($comments($otherTenant))->toBe(1);
});

test('rls command disables rls on tables without policies in a schema whose name needs quoting', function () {
    DB::statement('DROP SCHEMA IF EXISTS "TenantData" CASCADE');
    DB::statement('CREATE SCHEMA "TenantData"');
    DB::statement('CREATE TABLE "TenantData".foo (id int PRIMARY KEY)');
    DB::statement('ALTER TABLE "TenantData".foo ENABLE ROW LEVEL SECURITY');

    try {
        // Make "TenantData" the current schema
        DB::statement('SET search_path TO "TenantData", public');

        expect(DB::selectOne('SELECT relrowsecurity FROM pg_class WHERE oid = \'"TenantData".foo\'::regclass')->relrowsecurity)->toBeTrue();

        pest()->artisan('tenants:rls');

        expect(DB::selectOne('SELECT relrowsecurity FROM pg_class WHERE oid = \'"TenantData".foo\'::regclass')->relrowsecurity)->toBeFalse();
    } finally {
        DB::statement('SET search_path TO public');
        DB::statement('DROP SCHEMA "TenantData" CASCADE');
    }
});

test('policies in other schemas or with names that only look like rls policy names are ignored', function () {
    config(['tenancy.rls.manager' => TableRLSManager::class]);

    $postsPolicy = 'posts_rls_policy_' . app(CreateUserWithRLSPolicies::class)->hashPolicy(app(TableRLSManager::class)->generateQueries()['posts'])[0];

    Schema::create('foo', fn (Blueprint $table) => $table->id());

    // These would match our LIKE patterns if _ (a single-character wildcard) wasn't escaped
    DB::statement('CREATE POLICY postsxrlsxpolicy ON posts USING (true)');
    DB::statement('CREATE POLICY fooxrlsxpolicy ON foo USING (true)');

    // Tables with the same names as central tables, with policies named like ours
    DB::statement('DROP SCHEMA IF EXISTS other CASCADE');
    DB::statement('CREATE SCHEMA other');
    DB::statement('CREATE TABLE other.posts (id int)');
    DB::statement('CREATE TABLE other.foo (id int)');
    DB::statement("CREATE POLICY {$postsPolicy} ON other.posts USING (true)");
    DB::statement('CREATE POLICY foo_rls_policy ON other.foo USING (true)');

    $foreignPolicyCount = fn () => count(DB::select("SELECT 1 FROM pg_policies WHERE schemaname = 'other' OR policyname IN ('postsxrlsxpolicy', 'fooxrlsxpolicy')"));

    try {
        expect(DB::select('SELECT 1 FROM pg_policies'))->toHaveCount(4);

        pest()->artisan('tenants:rls');

        // tenants:rls creates policies for authors, posts and comments, even though other.posts has a policy with the expected name
        expect(DB::select('SELECT 1 FROM pg_policies'))->toHaveCount(7);
        expect($foreignPolicyCount())->toBe(4);

        // Only our policy for posts is dropped
        expect(Tenancy::dropRLSPolicies('posts'))->toBe(1);
        expect($foreignPolicyCount())->toBe(4);
    } finally {
        DB::statement('DROP SCHEMA other CASCADE');
    }
});
