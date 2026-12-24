# dbpgsql

Simple, safe PostgreSQL library for PHP 8. Write SQL when you want SQL, use the builder when it saves you time, and treat JSONB as a first-class citizen. Works beside **Laravel**, **Symfony**, **CakePHP**, **CodeIgniter** and **Yii**. It does not replace their ORM.

Package: `inclitoleo/dbpgsql`  
Namespace: `Inclitoleo\Pgsql\`  
PHP: `>= 8.1` with `pdo_pgsql`, no other dependency  
License: GPL-3.0-or-later

Code written for v1 (`PostgreSqlClient`) keeps working. See [Migrating from v1](#migrating-from-v1).

## Install

```shell
composer require inclitoleo/dbpgsql
```

## Quick start

```php
use Inclitoleo\Pgsql\Database;

$db = Database::connect('postgresql://app:secret@localhost:5432/app?sslmode=require');

$account = $db->table('account')->insert(['name' => 'Ada', 'data' => ['city' => 'Recife']]);
echo $account->id; // the stored row comes back, with id and defaults

$accounts = $db->table('account')
    ->where('active', true)
    ->where('data->city', 'Recife')
    ->orderBy('name')
    ->limit(10)
    ->get();

$rows = $db->select('SELECT * FROM account WHERE id = ?', [1]);
```

There is no table to register. The connection opens on the first query. `connect()` also accepts an array:

```php
$db = Database::connect([
    'host' => '127.0.0.1', 'port' => 5432, 'database' => 'app', 'username' => 'app', 'password' => 'secret',
    'sslmode' => 'verify-full', 'sslrootcert' => '/etc/ssl/ca.pem', // optional
    'search_path' => 'tenant,public', 'timezone' => 'America/Sao_Paulo', // optional
]);
```

## Raw SQL

```php
$db->select('SELECT * FROM account WHERE name = :name', ['name' => 'Ada']); // list of objects
$db->selectOne('SELECT * FROM account WHERE id = ?', [1]);                  // object or null
$db->scalar('SELECT count(*) FROM account');                                // one value
$db->execute('UPDATE account SET name = ? WHERE id = ?', ['Ada', 1]);       // affected rows
```

Joins, CTEs, window functions and full-text search are plain SQL. Write the JSON operator `?` as `??`, because PDO reads a single `?` as a placeholder.

## JSON

`json` and `jsonb` columns are **decoded automatically** into arrays, based on the real column type. A `text` column holding `{"a":1}` stays text. PHP arrays are **encoded automatically** when written.

```php
$table = $db->table('product');

$table->insert(['name' => 'Shirt', 'data' => ['color' => 'blue', 'sizes' => ['M', 'L'], 'price' => 90]]);
$table->find(1)->data['sizes'][0]; // 'M'
```

### Filtering

```php
$db->table('product')->where('data->color', 'blue');               // text
$db->table('product')->where('data->price', '>', 50);              // compared as a number, not as text
$db->table('product')->where('data->dimensions->height', 10);      // nested
$db->table('product')->where('data->sizes->0', 'M');               // array position
$db->table('product')->whereNull('data->discount');                // missing or null

$db->table('product')->whereJson('data', ['color' => 'blue']);     // contains (@>), uses a GIN index
$db->table('product')->whereJson('data->sizes', ['M']);            // array contains
$db->table('product')->whereJsonHas('data', 'discount');           // key exists, even if null
$db->table('product')->whereJsonPath('data', '$.items[*] ? (@.price > $min)', ['min' => 10]);
```

Numbers and booleans are compared by JSON type: `where('data->price', 50)` does not match the string `"50"`. As in PostgreSQL, a numeric key in a path is an array position.

For large tables, create the index and filter with `whereJson()`:

```sql
CREATE INDEX product_data_idx ON product USING gin (data);
```

### Changing part of a document

```php
$product = $db->table('product')->where('id', 1);

$product->update(['data->dimensions->height' => 12]);  // only this key; missing parents are created
$product->mergeJson('data', ['color' => 'red']);       // merges top-level keys
$product->removeJson('data->discount');
```

### Selecting

```php
$db->table('product')->select('name', 'data->sizes', 'data->>color as color')->get();
```

`->` returns JSON (decoded) and `->>` returns text, as in PostgreSQL.

### Details worth knowing

- `{}` is decoded to `[]`, which would be stored back as `[]`. Write `Json::of((object) [])` for an empty object.
- Send a scalar as JSON with `Json::of('text')` (`Inclitoleo\Pgsql\Value\Json`).
- PDO needs up to two small catalog queries to discover the type of each column that may be JSON. The answer is remembered for each SQL text. Turn decoding off with `Database::connect($config, decodeJson: false)`.

## Query builder

```php
use Inclitoleo\Pgsql\Database;

$query = $db->table('account as a')
    ->select('a.id', 'a.name', Database::raw('count(o.id) AS orders'))
    ->leftJoin('orders as o', 'o.account_id', '=', 'a.id')
    ->where(fn ($q) => $q->where('a.role', 'admin')->orWhere('a.balance', '>', 100)) // parentheses
    ->whereIn('a.id', [1, 2, 3])
    ->when($search, fn ($q) => $q->where('a.name', 'ilike', "%$search%"))
    ->groupBy('a.id')
    ->havingRaw('count(o.id) > ?', [2])
    ->orderBy('a.name');
```

| Read | |
|---|---|
| `get()`, `first()`, `firstOrFail()` | rows |
| `find($id)`, `findOrFail($id)` | by `id`, or another column as second argument |
| `value('name')`, `pluck('name', 'id')` | one column |
| `count()`, `exists()`, `sum()`, `avg()`, `min()`, `max()` | aggregates |
| `paginate(page: 2, perPage: 20)` | `items`, `total`, `lastPage`... |
| `cursor()` | streams millions of rows with constant memory |
| `toSql()`, `bindings()`, `explain()` | inspection |

| Write | |
|---|---|
| `insert($row)` | returns the stored row |
| `insertOrIgnore($row)` | `null` when it already exists |
| `insertMany($rows)` | in chunks, all or nothing |
| `upsert($rows, 'email', ['name'])` | `ON CONFLICT`; without the third argument, updates every other column |
| `update($values)`, `updateReturning($values)` | require a `where()` |
| `delete()`, `deleteReturning()` | require a `where()` |
| `increment('balance', 10)` | atomic; negative to decrement |

Also available: `whereRaw`, `whereNotIn`, `whereNull`, `whereNotNull`, `whereBetween`, `whereColumn`, `joinRaw`, `with` (CTE), `distinct`, `offset`, `lockForUpdate(skipLocked: true)`.

A builder changes as you call it. Running a query never changes it; use `clone` to branch one.

### Typed objects

```php
final class Account
{
    public function __construct(
        public readonly int $id,
        public readonly Status $status,               // backed enum
        public readonly array $data,                  // jsonb
        public readonly DateTimeImmutable $createdAt, // created_at
    ) {}
}

$account = $db->table('account')->as(Account::class)->findOrFail(1);
```

### Values

Booleans, dates, backed enums, UUID objects, floats and streams (`bytea`) can be passed directly. PHP arrays become JSON. For a native PostgreSQL array:

```php
use Inclitoleo\Pgsql\Value\PgArray;

$row = $db->table('post')->insert(['tags' => PgArray::of(['php', 'pg'])]); // text[]
PgArray::parse($row->tags); // ['php', 'pg']
```

`numeric` is returned as a string, to keep its precision.

## Transactions

```php
$db->transaction(function (Database $db): void {
    $db->table('account')->where('id', 1)->increment('balance', -50);
    $db->table('account')->where('id', 2)->increment('balance', 50);
}, attempts: 3); // runs again on deadlock or serialization failure
```

Nested calls use savepoints. The original exception is rethrown after the rollback. If you catch a failed query inside the callback, the transaction is still reported as failed, because PostgreSQL has already discarded it. To recover from an expected failure, put that query in a nested `transaction()`.

## Frameworks

### Laravel

Nothing to configure: the provider is discovered and uses the `pgsql` connection of `config/database.php`.

```php
use Inclitoleo\Pgsql\Database;

public function index(Database $db)
{
    return $db->table('account')->whereJson('data', ['vip' => true])->get();
}
```

It **shares the connection and the transactions** of Laravel. `DB::transaction()`, Eloquent and `afterCommit()` work together with this library, and its queries show up in `DB::listen()`. A facade is available as `Inclitoleo\Pgsql\Laravel\Pgsql`. For another connection, set `DBPGSQL_CONNECTION`, or publish the configuration:

```shell
php artisan vendor:publish --tag=dbpgsql-config
```

### Symfony

```yaml
# config/services.yaml
services:
    Inclitoleo\Pgsql\Database:
        factory: ['Inclitoleo\Pgsql\Database', 'connect']
        arguments: ['%env(DATABASE_URL)%']
```

To share Doctrine's connection (driver `pdo_pgsql`) instead of opening another:

```php
$db = Database::fromPdo(fn () => $doctrineConnection->getNativeConnection());
```

### CakePHP

```php
$db = Database::connect(Configure::read('Datasources.default'));
```

### CodeIgniter 4

```php
$db = Database::connect(config('Database')->default);
```

### Yii 2

```php
$db = Database::fromPdo(fn () => Yii::$app->db->getMasterPdo());
```

### Anything else with PDO

`Database::fromPdo($pdo)` works with any `pgsql` PDO connection and nests inside a transaction that is already open. If the framework counts transaction levels, as Laravel does, pass a `TransactionManager` as second argument so that both sides agree.

## Security

- Values are always sent apart from the SQL, never interpolated or emulated, even on a shared connection that has emulation turned on. PostgreSQL itself then refuses stacked statements.
- Table and column names are validated and quoted. Operators and sort directions come from a fixed list.
- `update()` and `delete()` without a `where()` throw, and so does a `limit()` they would have to ignore.
- Exception messages carry no SQL, values or credentials. The password is hidden from dumps and, on PHP 8.2+, from stack traces.

Two things remain your responsibility. SQL given to `raw()`, `whereRaw()`, `select()` and similar runs as written, so pass user input through the bindings. And quoting a column name does not decide whether the user may see it, so for a column that comes from the request use:

```php
$query->orderByAllowed($_GET['sort'], ['name', 'created_at'], $_GET['direction']);
```

## Errors

```php
use Inclitoleo\Pgsql\Exception\ConstraintViolationException;
use Inclitoleo\Pgsql\Exception\PgsqlException;

try {
    $db->table('account')->insert($row);
} catch (ConstraintViolationException $e) {
    if ($e->isUnique() && $e->getConstraint() === 'account_email_key') {
        // e-mail already registered
    }
} catch (PgsqlException $e) {
    $logger->error($e->getDetail()); // full text of the driver, for your logs only
    echo $e->toJson();               // {"code":500}, for the client
}
```

| Exception | Code | When |
|---|---|---|
| `ConstraintViolationException` | 409 / 422 | unique, foreign key and exclusion / not null and check |
| `QueryException` | 403, 404, 500 | permission denied, missing table or column, anything else |
| `ConnectionException` | 500 | could not connect |
| `NotFoundException` | 404 | `firstOrFail()`, `findOrFail()` |
| `InvalidIdentifierException` | 403 | name, operator or direction rejected |
| `ConfigurationException` | 500 | invalid configuration or use of the library |

`'debug' => true` in the configuration puts the driver message in `getMessage()`. Use it only on your machine.

To log queries or find slow ones:

```php
$db->listen(fn (string $sql, array $bindings, float $ms) => $ms > 200 && $logger->warning($sql));
```

## PgBouncer, Neon, Supabase and replicas

It works behind poolers in transaction mode with no configuration, because no named prepared statement is left on the server. There, avoid `search_path` and `timezone` in the configuration: they are session settings, and the pooler shares sessions. Set them on the role instead (`ALTER ROLE app SET timezone = 'UTC'`).

For a read replica, create a second `Database` and choose explicitly which one to use.

## Migrating from v1

`PostgreSqlClient` and the `INCLITO*` constants still work, now on top of the new library. What changed:

| v1 | Now |
|---|---|
| PHP >= 7.2 | PHP >= 8.1 |
| Errors, with paths and data, were echoed on the page | Written to the PHP error log. The method returns `false`, `0` or `[]`. With `const INCLITOSTRICT = true;` the exception is thrown |
| `select($table, $field, 0)` or `''` ignored the filter and returned the first row | The filter is always applied |
| `select_all()` with type `U` failed with a `TypeError` | Returns the object, or `false` |
| `delete()` | Still `true` only when something was removed |
| Names could contain SQL | Only names are accepted; use `select_all()` or `execute()` for SQL |

`select_all()` and `execute()` now accept bindings as last argument. Use them instead of concatenating values.

| v1 | New API |
|---|---|
| `$db->insert('account', $obj)` | `$db->table('account')->insert($obj)->id` |
| `$db->select('account', 'id', 1)` | `$db->table('account')->find(1)` |
| `$db->select_s('account', ['name', 'ASC'])` | `$db->table('account')->orderBy('name')->get()` |
| `$db->select_all($sql, 'A')` | `$db->select($sql, $bindings)` |
| `$db->update('account', $obj, 'id', 1)` | `$db->table('account')->where('id', 1)->update($obj)` |
| `$db->delete('account', 'id', 1)` | `$db->table('account')->where('id', 1)->delete()` |

`$client->db()` returns the new API on the same connection, so you can migrate one call at a time.

## Tests

```shell
docker compose -f docker-compose.test.yml up -d --wait
composer install
composer test
composer analyse
```

Set `PGSQL_TEST_URL` to use another server. **The tests drop and recreate the tables `account` and `orders`.**
