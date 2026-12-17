<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Database\MySqlConnection;
use Exceedone\Exment\Middleware\Initialize;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Env;
use PDO;

/**
 * The TLS options of PDO that config/database.php sets for MySQL and MariaDB are kept when
 * Exment sets the options of the connection (Initialize::initializeConfig(), #3058).
 */
class PdoTlsOptionsTest extends UnitTestBase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (MySqlConnection::PDO_MYSQL_TLS_ATTRIBUTES as $name) {
            if (is_null(MySqlConnection::pdoMysqlAttribute($name))) {
                $this->markTestSkipped("pdo_mysql has no {$name}");
            }
        }
        // the mariadb connection without TLS options of its own (e.g. MYSQL_ATTR_SSL_CA of .env)
        Config::set('database.connections.mariadb.options', []);
    }

    public function testEachTlsOptionOfMysqlIsKept(): void
    {
        Config::set('database.connections.mysql.options', $this->pdoOptions([
            'SSL_CA' => '/etc/exment/ca.pem',
            'SSL_CAPATH' => '/etc/ssl/certs',
            'SSL_CERT' => '/etc/exment/client-cert.pem',
            'SSL_KEY' => '/etc/exment/client-key.pem',
            'SSL_CIPHER' => 'TLS_AES_256_GCM_SHA384',
            'SSL_VERIFY_SERVER_CERT' => true,
        ]));
        Initialize::initializeConfig(false);

        $options = Config::get('database.connections.mysql.options');
        $this->assertSame('/etc/exment/ca.pem', $options[$this->attribute('SSL_CA')]);
        $this->assertSame('/etc/ssl/certs', $options[$this->attribute('SSL_CAPATH')]);
        $this->assertSame('/etc/exment/client-cert.pem', $options[$this->attribute('SSL_CERT')]);
        $this->assertSame('/etc/exment/client-key.pem', $options[$this->attribute('SSL_KEY')]);
        $this->assertSame('TLS_AES_256_GCM_SHA384', $options[$this->attribute('SSL_CIPHER')]);
        $this->assertTrue($options[$this->attribute('SSL_VERIFY_SERVER_CERT')]);
        // the options of Exment are set as before
        $this->assertSame(PDO::CASE_LOWER, $options[PDO::ATTR_CASE]);
        $this->assertTrue($options[$this->attribute('LOCAL_INFILE')]);

        // the mariadb connection (a copy of mysql) has them too
        $mariadb = Config::get('database.connections.mariadb');
        $this->assertSame('mariadb', $mariadb['driver']);
        $this->assertSame($options, $mariadb['options']);
    }

    public function testFalseIsKept(): void
    {
        Config::set('database.connections.mysql.options', $this->pdoOptions([
            'SSL_CA' => '/etc/exment/ca.pem',
            'SSL_VERIFY_SERVER_CERT' => false,
        ]));
        Initialize::initializeConfig(false);

        $options = Config::get('database.connections.mysql.options');
        $this->assertArrayHasKey($this->attribute('SSL_VERIFY_SERVER_CERT'), $options);
        $this->assertFalse($options[$this->attribute('SSL_VERIFY_SERVER_CERT')]);
        $this->assertFalse(Config::get('database.connections.mariadb.options')[$this->attribute('SSL_VERIFY_SERVER_CERT')]);
    }

    public function testNullAndEmptyFilesAreNotSet(): void
    {
        Config::set('database.connections.mysql.options', $this->pdoOptions([
            'SSL_CERT' => null,
            'SSL_KEY' => '',
            'SSL_VERIFY_SERVER_CERT' => null,
        ]));
        Initialize::initializeConfig(false);

        $options = Config::get('database.connections.mysql.options');
        $this->assertArrayNotHasKey($this->attribute('SSL_CERT'), $options);
        $this->assertArrayNotHasKey($this->attribute('SSL_KEY'), $options);
        $this->assertArrayNotHasKey($this->attribute('SSL_VERIFY_SERVER_CERT'), $options);
    }

    public function testTheTlsOptionsOfMariadbAreKept(): void
    {
        Config::set('database.connections.mysql.options', $this->pdoOptions([
            'SSL_CA' => '/etc/exment/ca.pem',
            'SSL_CERT' => '/etc/exment/mysql-cert.pem',
        ]));
        // DB_CONNECTION=mariadb: the TLS options set on the mariadb connection itself
        Config::set('database.connections.mariadb.options', $this->pdoOptions([
            'SSL_CERT' => '/etc/exment/mariadb-cert.pem',
            'SSL_KEY' => '/etc/exment/mariadb-key.pem',
            'SSL_VERIFY_SERVER_CERT' => false,
        ]) + [PDO::ATTR_CASE => PDO::CASE_NATURAL]);
        Initialize::initializeConfig(false);

        $mysql = Config::get('database.connections.mysql.options');
        $mariadb = Config::get('database.connections.mariadb.options');
        $this->assertSame('mariadb', Config::get('database.connections.mariadb.driver'));
        // the ones of mariadb win; the ones mariadb has not come from mysql
        $this->assertSame('/etc/exment/ca.pem', $mariadb[$this->attribute('SSL_CA')]);
        $this->assertSame('/etc/exment/mariadb-cert.pem', $mariadb[$this->attribute('SSL_CERT')]);
        $this->assertSame('/etc/exment/mariadb-key.pem', $mariadb[$this->attribute('SSL_KEY')]);
        $this->assertFalse($mariadb[$this->attribute('SSL_VERIFY_SERVER_CERT')]);
        // the options of Exment are the ones of mysql
        $this->assertSame(PDO::CASE_LOWER, $mariadb[PDO::ATTR_CASE]);
        // mysql is not changed by them
        $this->assertSame('/etc/exment/mysql-cert.pem', $mysql[$this->attribute('SSL_CERT')]);
        $this->assertArrayNotHasKey($this->attribute('SSL_KEY'), $mysql);
    }

    public function testWithoutTlsNothingChanges(): void
    {
        Config::set('database.connections.mysql.options', [PDO::ATTR_CASE => PDO::CASE_NATURAL]);
        Config::set('database.connections.mariadb.options', []);
        Initialize::initializeConfig(false);

        $expected = [
            PDO::ATTR_CASE => PDO::CASE_LOWER,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_ORACLE_NULLS => PDO::NULL_NATURAL,
            PDO::ATTR_STRINGIFY_FETCHES => true,
            PDO::ATTR_EMULATE_PREPARES => true,
            $this->attribute('LOCAL_INFILE') => true,
        ];
        // the CA of .env (MYSQL_ATTR_SSL_CA), as before
        $envCa = Env::get('MYSQL_ATTR_SSL_CA');
        if (!empty($envCa)) {
            $expected[$this->attribute('SSL_CA')] = $envCa;
        }
        $this->assertSame($expected, Config::get('database.connections.mysql.options'));

        // the mariadb connection is the one of mysql, as before
        $mysql = Config::get('database.connections.mysql');
        $mysql['driver'] = 'mariadb';
        $this->assertSame($mysql, Config::get('database.connections.mariadb'));
    }

    public function testTheConfigCanBeCachedAndSetAgain(): void
    {
        Config::set('database.connections.mysql.options', $this->pdoOptions([
            'SSL_CA' => '/etc/exment/ca.pem',
            'SSL_KEY' => '/etc/exment/client-key.pem',
            'SSL_VERIFY_SERVER_CERT' => false,
        ]));
        Config::set('database.connections.mariadb.options', $this->pdoOptions([
            'SSL_CERT' => '/etc/exment/mariadb-cert.pem',
        ]));
        Initialize::initializeConfig(false);
        $connections = Config::get('database.connections');

        // config:cache writes the config with var_export, read with require
        $file = tempnam(sys_get_temp_dir(), 'exment-config-');
        $this->assertIsString($file);
        try {
            file_put_contents($file, '<?php return ' . var_export($connections, true) . ';' . PHP_EOL);
            $this->assertSame($connections, require $file);
        } finally {
            @unlink($file);
        }

        // after config:cache, the config is set again on each start: the same
        Initialize::initializeConfig(false);
        $this->assertSame($connections, Config::get('database.connections'));
    }

    /**
     * @param array<string, mixed> $tls
     * @return array<int, mixed>
     */
    private function pdoOptions(array $tls): array
    {
        $options = [];
        foreach ($tls as $name => $value) {
            $options[$this->attribute($name)] = $value;
        }
        return $options;
    }

    private function attribute(string $name): int
    {
        return intval(MySqlConnection::pdoMysqlAttribute($name));
    }
}
