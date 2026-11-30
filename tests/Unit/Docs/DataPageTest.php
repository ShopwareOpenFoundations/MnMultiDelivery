<?php declare(strict_types=1);

namespace Mn\MultiDelivery\Tests\Unit\Docs;

use Mn\MultiDelivery\Service\CustomFieldInstaller;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\Event\NestedEventCollection;

/**
 * docs/data-and-privacy.md lists every piece of data the plugin stores (R12):
 * one case per kind of data. The expected items come from the code (the
 * settings in config.xml, the custom field sets CustomFieldInstaller writes,
 * the cart extension constants in src/Cart), never from a copy, so a new
 * setting, custom field or cart extension fails here until the page has it.
 */
class DataPageTest extends TestCase
{
    private const PAGE = 'docs/data-and-privacy.md';

    public function testEverySettingKeyIsListed(): void
    {
        $config = simplexml_load_file(self::root() . '/src/Resources/config/config.xml');
        static::assertNotFalse($config);

        $expected = [];
        // only input fields hold a value; components (the country-mode explanation) store nothing
        foreach ($config->xpath('//input-field/name') ?: [] as $name) {
            $expected[] = 'MnMultiDelivery.config.' . $name;
        }
        static::assertNotSame([], $expected, 'config.xml defines settings');

        $listed = array_keys(self::tableRows(self::section('Configuration')));
        sort($expected);
        sort($listed);
        static::assertSame($expected, $listed, 'the page lists exactly the setting keys of config.xml');
    }

    public function testEveryCustomFieldIsListedWithPurposeContentsRetentionAndConsent(): void
    {
        $sets = $this->installedCustomFieldSets();
        static::assertNotSame([], $sets, 'CustomFieldInstaller installs custom field sets');

        $section = self::section('Order data');
        $rows = self::tableRows($section);

        $expected = [];
        foreach ($sets as $set) {
            static::assertStringContainsString('`' . $set['name'] . '`', $section, 'custom field set ' . $set['name'] . ' is named in "Order data"');
            foreach ($set['entities'] as $entity) {
                foreach ($set['fields'] as $field) {
                    $expected[] = $entity . '.customFields.' . $field;
                }
            }
        }
        $listed = array_keys($rows);
        sort($expected);
        sort($listed);
        static::assertSame($expected, $listed, 'the page lists exactly the custom fields CustomFieldInstaller registers');

        foreach ($rows as $field => $cells) {
            static::assertCount(4, $cells, $field . ': purpose, contents and personal data, retention, consent');
            foreach ($cells as $cell) {
                static::assertNotSame('', $cell, $field . ' has an empty cell');
            }
        }

        $uninstalling = self::section('Uninstalling');
        foreach ($sets as $set) {
            static::assertStringContainsString('`' . $set['name'] . '`', $uninstalling, 'uninstalling names what happens to ' . $set['name']);
        }
    }

    public function testEveryCartExtensionIsListedWithPurposePersonalDataRetentionAndConsent(): void
    {
        $expected = self::cartExtensions();
        static::assertNotSame([], $expected, 'src/Cart defines cart extensions');

        $rows = self::tableRows(self::section('Cart'));
        $listed = array_keys($rows);
        sort($listed);
        static::assertSame($expected, $listed, 'the page lists exactly the cart extensions of src/Cart');

        foreach ($rows as $extension => $cells) {
            static::assertCount(4, $cells, $extension . ': purpose, personal data, retention, consent');
            foreach ($cells as $cell) {
                static::assertNotSame('', $cell, $extension . ' has an empty cell');
            }
        }
    }

    private static function root(): string
    {
        return \dirname(__DIR__, 3);
    }

    /**
     * The text of the page's "## <heading>" section, up to the next "## ".
     */
    private static function section(string $heading): string
    {
        $page = file_get_contents(self::root() . '/' . self::PAGE);
        static::assertIsString($page);
        foreach (preg_split('/^## /m', $page) ?: [] as $part) {
            if (str_starts_with($part, $heading . "\n")) {
                return $part;
            }
        }
        static::fail('section "' . $heading . '" not found in ' . self::PAGE);
    }

    /**
     * Markdown table rows whose first cell is a single code span: its text => the other cells.
     *
     * @return array<string, list<string>>
     */
    private static function tableRows(string $section): array
    {
        $rows = [];
        foreach (explode("\n", $section) as $line) {
            if (preg_match('/^\|\s*`([^`|]+)`\s*\|(.*)\|\s*$/', $line, $match) !== 1) {
                continue;
            }
            $rows[$match[1]] = array_map('trim', explode('|', $match[2]));
        }

        return $rows;
    }

    /**
     * What CustomFieldInstaller::install() writes: per set its name, the
     * entities it is related to and its field names.
     *
     * @return list<array{name: string, entities: list<string>, fields: list<string>}>
     */
    private function installedCustomFieldSets(): array
    {
        $payload = [];
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('upsert')->willReturnCallback(static function (array $data, Context $context) use (&$payload): EntityWrittenContainerEvent {
            $payload = array_merge($payload, $data);

            return new EntityWrittenContainerEvent($context, new NestedEventCollection(), []);
        });
        (new CustomFieldInstaller($repository))->install(Context::createDefaultContext());

        $sets = [];
        foreach ($payload as $set) {
            $sets[] = [
                'name' => (string) $set['name'],
                'entities' => array_values(array_map(static fn (array $relation): string => (string) $relation['entityName'], $set['relations'] ?? [])),
                'fields' => array_values(array_map(static fn (array $field): string => (string) $field['name'], $set['customFields'] ?? [])),
            ];
        }

        return $sets;
    }

    /**
     * The values of every constant named *EXTENSION in the classes under src/Cart
     * (the extensions the plugin adds to carts and their deliveries).
     *
     * @return list<string>
     */
    private static function cartExtensions(): array
    {
        $names = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root() . '/src/Cart', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            \assert($file instanceof \SplFileInfo);
            // class files only (no editor or OS leftovers such as ._Foo.php)
            if (preg_match('/^[A-Z]\w*\.php$/', $file->getFilename()) !== 1) {
                continue;
            }
            $relative = substr($file->getPathname(), \strlen(self::root() . '/src/'), -4);
            $class = 'Mn\\MultiDelivery\\' . str_replace('/', '\\', $relative);
            static::assertTrue(class_exists($class) || interface_exists($class), $class . ' loads');
            foreach ((new \ReflectionClass($class))->getReflectionConstants() as $constant) {
                if (str_ends_with($constant->getName(), 'EXTENSION') && $constant->getDeclaringClass()->getName() === $class && \is_string($constant->getValue())) {
                    $names[$constant->getValue()] = true;
                }
            }
        }
        $names = array_keys($names);
        sort($names);

        return $names;
    }
}
