<?php
declare(strict_types=1);

/**
 * ITCS333 A5 — Products CRUD API (PDO + prepared statements).
 *
 *   GET    /api/products.php          -> 200 list of products
 *   GET    /api/products.php?id=N     -> 200 product | 404
 *   POST   /api/products.php          -> 201 created product | 422
 *   PUT    /api/products.php?id=N     -> 200 updated product | 404 | 422
 *   DELETE /api/products.php?id=N     -> 200 {"deleted":true} | 404
 */

header('Content-Type: application/json');

require_once __DIR__ . '/../../src/db.php';

/** Send a JSON response with the given status code and stop. */
function respond(int $status, $payload): void
{
    http_response_code($status);
    echo json_encode($payload);
    exit;
}

/**
 * Read ?id= from the query string. Returns a positive int, or null if the
 * value is missing/not a whole number (e.g. "1 OR 1=1" is rejected here,
 * before it ever reaches SQL).
 */
function requestedId(): ?int
{
    if (!isset($_GET['id']) || !is_string($_GET['id'])) {
        return null;
    }
    $raw = trim($_GET['id']);
    if ($raw === '' || !ctype_digit($raw)) {
        return null;
    }
    $id = (int) $raw;
    return $id > 0 ? $id : null;
}

/** Decode the JSON request body into an associative array (400 if malformed). */
function jsonBody(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || (array_is_list($data) && $data !== [])) {
        respond(400, ['error' => 'invalid JSON body']);
    }
    return $data;
}

/**
 * Validate product fields. Returns [cleanData, errors].
 *  - name:  required string, 1–100 chars (after trimming)
 *  - price: required number >= 0
 *  - stock: optional integer >= 0 (default 0)
 */
function validateProduct(array $in): array
{
    $errors = [];
    $clean = [];

    // name
    if (!array_key_exists('name', $in) || !is_string($in['name'])) {
        $errors['name'] = 'name is required';
    } else {
        $name = trim($in['name']);
        $len = function_exists('mb_strlen') ? mb_strlen($name) : strlen($name);
        if ($len < 1 || $len > 100) {
            $errors['name'] = 'name must be 1-100 characters';
        } else {
            $clean['name'] = $name;
        }
    }

    // price
    $price = $in['price'] ?? null;
    if ($price === null || is_bool($price) || !is_numeric($price)) {
        $errors['price'] = 'price is required and must be a number';
    } elseif ((float) $price < 0) {
        $errors['price'] = 'price must be >= 0';
    } else {
        $clean['price'] = (float) $price;
    }

    // stock (optional)
    $stock = $in['stock'] ?? 0;
    if (is_string($stock) && ctype_digit($stock)) {
        $stock = (int) $stock;
    }
    if (!is_int($stock)) {
        $errors['stock'] = 'stock must be an integer';
    } elseif ($stock < 0) {
        $errors['stock'] = 'stock must be >= 0';
    } else {
        $clean['stock'] = $stock;
    }

    return [$clean, $errors];
}

/** Fetch a single product by id, or null. */
function findProduct(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT id, name, price, stock FROM products WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch();
    return $row ? formatRow($row) : null;
}

/** Normalise column types so SQLite and MySQL return the same JSON. */
function formatRow(array $row): array
{
    return [
        'id'    => (int) $row['id'],
        'name'  => (string) $row['name'],
        'price' => (float) $row['price'],
        'stock' => (int) $row['stock'],
    ];
}

try {
    $pdo = db();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $hasId = isset($_GET['id']);
    $id = requestedId();

    switch ($method) {
        case 'GET':
            if (!$hasId) {
                $stmt = $pdo->prepare('SELECT id, name, price, stock FROM products ORDER BY id');
                $stmt->execute();
                respond(200, array_map('formatRow', $stmt->fetchAll()));
            }
            $product = $id === null ? null : findProduct($pdo, $id);
            if ($product === null) {
                respond(404, ['error' => 'not found']);
            }
            respond(200, $product);

        case 'POST':
            [$data, $errors] = validateProduct(jsonBody());
            if ($errors) {
                respond(422, ['error' => 'validation', 'fields' => $errors]);
            }
            $stmt = $pdo->prepare(
                'INSERT INTO products (name, price, stock) VALUES (:name, :price, :stock)'
            );
            $stmt->execute([
                ':name'  => $data['name'],
                ':price' => $data['price'],
                ':stock' => $data['stock'],
            ]);
            $newId = (int) $pdo->lastInsertId();
            respond(201, findProduct($pdo, $newId) ?? ['id' => $newId] + $data);

        case 'PUT':
            $existing = $id === null ? null : findProduct($pdo, $id);
            if ($existing === null) {
                respond(404, ['error' => 'not found']);
            }
            // Fields not sent keep their current values (allows partial updates).
            $merged = array_merge(
                ['name' => $existing['name'], 'price' => $existing['price'], 'stock' => $existing['stock']],
                jsonBody()
            );
            [$data, $errors] = validateProduct($merged);
            if ($errors) {
                respond(422, ['error' => 'validation', 'fields' => $errors]);
            }
            $stmt = $pdo->prepare(
                'UPDATE products SET name = :name, price = :price, stock = :stock WHERE id = :id'
            );
            $stmt->execute([
                ':name'  => $data['name'],
                ':price' => $data['price'],
                ':stock' => $data['stock'],
                ':id'    => $id,
            ]);
            respond(200, findProduct($pdo, $id));

        case 'DELETE':
            if ($id === null) {
                respond(404, ['error' => 'not found']);
            }
            $stmt = $pdo->prepare('DELETE FROM products WHERE id = :id');
            $stmt->execute([':id' => $id]);
            if ($stmt->rowCount() === 0) {
                respond(404, ['error' => 'not found']);
            }
            respond(200, ['deleted' => true]);

        default:
            header('Allow: GET, POST, PUT, DELETE');
            respond(405, ['error' => 'method not allowed']);
    }
} catch (Throwable $e) {
    // Never leak SQL/driver details to the client.
    respond(500, ['error' => 'server error']);
}