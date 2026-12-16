<?php
/**
 * db_connect.php
 * Returns a mysqli connection to the airlines DB (singleton).
 *
 * This file only defines db_connect() (+ db_try_connect()); it does NOT
 * connect eagerly. Legacy files that include this file and use $conn
 * directly still work because db_connect() is also exposed as $GLOBALS['conn']
 * lazily, and a null-safe proxy is provided for direct $conn use.
 */

// ---- singleton factory ----------------------------------------------------
function db_connect(): mysqli {
    static $instance = null;
    if ($instance !== null) return $instance;

    // @: we surface failures via the return path instead of warnings.
    $instance = @mysqli_connect('localhost', 'root', '', 'airlines');
    if (!$instance) {
        throw new RuntimeException('Connection error: ' . mysqli_connect_error());
    }
    mysqli_set_charset($instance, 'utf8mb4');
    return $instance;
}

/**
 * Soft-connect variant: returns the shared connection, or null (with the
 * error recorded in $dbError) when the database is unreachable.
 * Callers that can degrade gracefully (header.php, admin.php $dbError)
 * use this instead of db_connect(), so a down MySQL no longer hard-dies
 * public pages.
 */
function db_try_connect(?string &$dbError = null): ?mysqli {
    try {
        return db_connect();
    } catch (RuntimeException $e) {
        $dbError = $e->getMessage();
        return null;
    }
}

// ---- backward-compat lazy $conn -------------------------------------------
// Files that do `require 'config/db_connect.php'` and then use $conn
// (ticket.php, login.php, Ad_log.php, ...) get a lazy proxy: the real
// mysqli connection is created on first use, not at include time, so
// including this file can never die() or leak warnings.
$GLOBALS['conn'] = new class {
    private ?mysqli $real = null;

    private function real(): mixed {
        if ($this->real === null) $this->real = db_connect();
        return $this->real;
    }

    public function __call($name, $args) {
        $r = $this->real();
        return $r->$name(...$args);
    }

    public function __get($prop) {
        $r = $this->real();
        return $r->$prop;
    }

    public function __isset($prop): bool {
        $r = $this->real();
        return isset($r->$prop);
    }

    public function __set($prop, $value): void {
        $r = $this->real();
        $r->$prop = $value;
    }

    /** Db row / result access via mysqli procedural helpers is NOT proxied; use $r->... methods. */
    public function unwrap(): mixed { return $this->real(); }
};
