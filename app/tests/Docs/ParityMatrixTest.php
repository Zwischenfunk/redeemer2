<?php

namespace App\Tests\Docs;

use PHPUnit\Framework\TestCase;

/**
 * Guard of the parity matrix (docs/paritaet.md, section 7.6): every mandatory row of sections 3.1 to 3.6 and 5 and every
 * deviation of section 7 names concrete tests, and every named test exists. It reads only the document and the test
 * classes, so it needs no stack. That the named tests are green is the job of the full suite.
 *
 * Reference format in a Test cell: `ShortClassName::testMethod` in backticks. In sections 3.3 to 3.5 the references
 * after the marker "neg:" are the negative tests (foreign object or missing right → denied). A cell may also name a
 * script test file (`name.test.cjs`); it counts in addition to the PHPUnit references, never alone.
 */
final class ParityMatrixTest extends TestCase
{
    private const DOCUMENT = __DIR__.'/../../docs/paritaet.md';

    /** Rows and deviations never disappear silently; a change of these numbers is a change of the matrix. */
    private const ROWS = 88;
    private const DEVIATIONS = 20;

    /** Sections whose rows also need a negative test (`@PAR-<ID>-neg`). */
    private const NEGATIVE_SECTIONS = ['3.3', '3.4', '3.5'];

    private const REFERENCE = '/`([A-Za-z0-9_]+Test)::(test[A-Za-z0-9_]+)`/';
    private const SCRIPT = '/`([a-z0-9-]+\.test\.cjs)`/';

    /** @var array<string, class-string>|null */
    private ?array $classes = null;

    public function testEveryMandatoryRowNamesExistingTests(): void
    {
        $rows = $this->matrixRows();
        $problems = [];
        foreach ($rows as $id => [$section, $cell]) {
            [$positive, $negative] = array_pad(preg_split('/\bneg:/', $cell, 2) ?: [], 2, '');
            if ([] === $this->references($positive)) {
                $problems[] = $id.': no test reference';
            }
            if (in_array($section, self::NEGATIVE_SECTIONS, true) && [] === $this->references($negative)) {
                $problems[] = $id.': no negative test reference (neg:)';
            }
            array_push($problems, ...$this->unresolved($id, $cell));
        }

        self::assertSame([], $problems, implode("\n", $problems));
        self::assertCount(self::ROWS, $rows, 'Number of matrix rows in sections 3.1 to 3.6 and 5.');
    }

    public function testEveryDeviationNamesExistingTests(): void
    {
        $deviations = $this->deviations();
        $tests = $this->deviationTests();
        $problems = [];
        foreach ($deviations as $id) {
            $cell = $tests[$id] ?? '';
            if ([] === $this->references($cell)) {
                $problems[] = $id.': no test reference in section 7.6';
            }
            array_push($problems, ...$this->unresolved($id, $cell));
        }
        foreach (array_diff(array_keys($tests), $deviations) as $unknown) {
            $problems[] = $unknown.': listed in section 7.6, but not a deviation of section 7';
        }

        self::assertSame([], $problems, implode("\n", $problems));
        self::assertCount(self::DEVIATIONS, $deviations, 'Number of deviations in section 7.');
    }

    public function testTheGuardRejectsBrokenReferences(): void
    {
        self::assertSame([], $this->unresolved('X', '`ParityMatrixTest::testEveryMandatoryRowNamesExistingTests` `nodes.test.cjs`'));
        self::assertSame(['X: unknown test class NoSuchTest'], $this->unresolved('X', '`NoSuchTest::testA`'));
        self::assertSame(['X: no test method ParityMatrixTest::testNothing'], $this->unresolved('X', '`ParityMatrixTest::testNothing`'));
        self::assertSame(['X: no script test none.test.cjs'], $this->unresolved('X', '`none.test.cjs`'));
        self::assertSame([], $this->references('`nodes.test.cjs`'), 'A script test alone is not enough.');
    }

    /** @return array<string, array{string, string}> matrix id => [section number, Test cell] */
    private function matrixRows(): array
    {
        $rows = [];
        foreach ($this->sections() as $number => $text) {
            $number = (string) $number;
            if (1 !== preg_match('/^(3\.[1-6]|5)$/', $number)) {
                continue;
            }
            foreach ($this->tableRows($text) as $cells) {
                if (1 === preg_match('/^PAR-[A-Z0-9]+-\d+$/', $cells[0])) {
                    $rows[$cells[0]] = [$number, $cells[count($cells) - 1]];
                }
            }
        }

        return $rows;
    }

    /** @return list<string> the deviation numbers of the table in section 7 */
    private function deviations(): array
    {
        $ids = [];
        foreach ($this->tableRows($this->sections()['7'] ?? '') as $cells) {
            if (1 === preg_match('/^A-\d+$/', $cells[0])) {
                $ids[] = $cells[0];
            }
        }

        return $ids;
    }

    /** @return array<string, string> deviation number => Test cell of the table in section 7.6 */
    private function deviationTests(): array
    {
        $tests = [];
        foreach ($this->tableRows($this->sections()['7.6'] ?? '') as $cells) {
            if (1 === preg_match('/^A-\d+$/', $cells[0])) {
                $tests[$cells[0]] = $cells[count($cells) - 1];
            }
        }

        return $tests;
    }

    /** @return array<array-key, string> section number ("3.1", "5", "7.6"; PHP turns "5" into an int key) => its text up to the next heading */
    private function sections(): array
    {
        $text = file_get_contents(self::DOCUMENT);
        self::assertIsString($text);
        preg_match_all('/^#{2,3} (\d+(?:\.\d+)?)\.? [^\n]*\n(.*?)(?=^#{2,3} |\z)/ms', $text, $matches, PREG_SET_ORDER);
        $sections = [];
        foreach ($matches as [, $number, $body]) {
            $sections[$number] = $body;
        }

        return $sections;
    }

    /** @return list<non-empty-list<string>> the trimmed cells of every table line; the separator line is skipped */
    private function tableRows(string $text): array
    {
        $rows = [];
        foreach (explode("\n", $text) as $line) {
            if (!str_starts_with($line, '|') || 1 === preg_match('/^\|[-| ]+\|$/', $line)) {
                continue;
            }
            // Splits at the pipes that are not inside backticks.
            $cells = preg_split('/\|(?=(?:[^`]*`[^`]*`)*[^`]*$)/', trim($line, " \t|")) ?: [''];
            $rows[] = array_map(trim(...), $cells); // trims each cell
        }

        return $rows;
    }

    /** @return list<string> the PHPUnit references of a cell part */
    private function references(string $text): array
    {
        preg_match_all(self::REFERENCE, $text, $matches);

        return $matches[0];
    }

    /** @return list<string> one problem per reference that does not name an existing test */
    private function unresolved(string $id, string $cell): array
    {
        $problems = [];
        preg_match_all(self::REFERENCE, $cell, $references, PREG_SET_ORDER);
        foreach ($references as [, $class, $method]) {
            $fqcn = $this->testClasses()[$class] ?? null;
            if (null === $fqcn) {
                $problems[] = $id.': unknown test class '.$class;
                continue;
            }
            $reflection = new \ReflectionClass($fqcn);
            if (!$reflection->hasMethod($method) || !$reflection->getMethod($method)->isPublic()) {
                $problems[] = $id.': no test method '.$class.'::'.$method;
            }
        }
        preg_match_all(self::SCRIPT, $cell, $scripts);
        foreach ($scripts[1] as $script) {
            if (!is_file(__DIR__.'/../Js/'.$script)) {
                $problems[] = $id.': no script test '.$script;
            }
        }

        return $problems;
    }

    /** @return array<string, class-string> short name => class of every concrete test case below tests/ */
    private function testClasses(): array
    {
        if (null !== $this->classes) {
            return $this->classes;
        }
        $classes = [];
        $root = realpath(__DIR__.'/..');
        self::assertIsString($root);
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || !str_ends_with($file->getFilename(), 'Test.php')) {
                continue;
            }
            $class = 'App\\Tests\\'.str_replace('/', '\\', substr($file->getPathname(), strlen($root) + 1, -4));
            if (!class_exists($class) || !is_subclass_of($class, TestCase::class) || (new \ReflectionClass($class))->isAbstract()) {
                continue;
            }
            $short = $file->getBasename('.php');
            // A short name used twice would make a reference ambiguous.
            self::assertArrayNotHasKey($short, $classes, 'Ambiguous test class name '.$short);
            $classes[$short] = $class;
        }

        return $this->classes = $classes;
    }
}
