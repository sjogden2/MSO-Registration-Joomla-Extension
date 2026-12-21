<?php

use PHPUnit\Framework\TestCase;

/**
 * A hidden tournament is locked in the admin (tech_docs/SECURITY.md, "Tournament status"): every admin
 * task that writes to a tournament's data must go through TournamentLock. This gate enumerates every
 * task the admin controllers expose (own and inherited public methods) and fails on one that is neither
 * guarded nor listed as not writing. A new write task therefore fails here until it calls the guard.
 */
class TournamentLockGateTest extends TestCase
{
    /** Tasks that do not change a tournament's data (reads, exports, previews, or they create a new tournament). */
    private const NOT_WRITING = [
        'display', 'getModel', 'cancel', 'edit', 'add', 'editAssociations', 'getFormFactory', 'setFormFactory',
        'saveImpact', 'deleteFormPreview', 'getChildren', 'getFieldValues', 'getHistory', 'getFormTree', 'exportCsv',
        'export',      // definition download
        'duplicate',   // copies into a new draft tournament; the source is untouched
        'import',      // creates a new tournament
        'teamRegistrations', // reads answers for the block-event counts
        'importCancel', // forgets the admin's staged CSV import (session only)
        'getEmails',   // an entry's email log
        'checkBounces', // site-wide bounce check (Check now): BounceCheck stores and notifies nothing of a hidden tournament
        'preview',     // renders a reminder without sending
    ];

    /**
     * Joomla's inherited tasks that write go through a table; those tables check the lock in store() and
     * delete() (testTablesGuardStoreAndDelete). The rest are no-ops on these tables (no published,
     * ordering or checked_out columns).
     */
    private const INHERITED_VIA_TABLE = ['save', 'delete', 'publish', 'reorder', 'saveorder', 'checkin', 'saveOrderAjax', 'runTransition', 'batch', 'reload'];

    /** Tables whose rows belong to a tournament and are written by inherited tasks or models. */
    private const TABLES = ['Tournament', 'Formdefinition', 'Formfield', 'Emailtemplate'];

    private static function source(\ReflectionMethod $m): string
    {
        $lines = file($m->getFileName());

        return implode('', array_slice($lines, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
    }

    /** The method's body plus the bodies of the private/protected helpers of its class it calls. */
    private static function reach(\ReflectionClass $class, \ReflectionMethod $m): string
    {
        $src = self::source($m);
        preg_match_all('/\$this->(\w+)\(/', $src, $calls);
        foreach (array_unique($calls[1]) as $name) {
            if ($class->hasMethod($name) && !$class->getMethod($name)->isPublic() && $class->getMethod($name)->getDeclaringClass()->getName() === $class->getName()) {
                $src .= self::source($class->getMethod($name));
            }
        }

        return $src;
    }

    public function testEveryAdminWriteTaskChecksTheLock(): void
    {
        $unguarded = [];
        foreach (glob(dirname(__DIR__, 2) . '/admin/src/Controller/*Controller.php') as $file) {
            $class = new \ReflectionClass('Joomla\\Component\\Regforms\\Administrator\\Controller\\' . basename($file, '.php'));
            foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
                $name = $m->getName();
                if ($m->isStatic() || str_starts_with($name, '__') || in_array($name, self::NOT_WRITING, true)) {
                    continue;
                }
                $own = str_starts_with($m->getDeclaringClass()->getName(), 'Joomla\\Component\\Regforms\\');
                if (!$own) {
                    // Joomla base controller methods: tasks only where Joomla dispatches them as such
                    if (in_array($name, self::INHERITED_VIA_TABLE, true) || !in_array($m->getDeclaringClass()->getShortName(), ['FormController', 'AdminController'], true)) {
                        continue;
                    }
                    $unguarded[] = $class->getShortName() . '::' . $name . ' (inherited)';
                    continue;
                }
                if (!str_contains(self::reach($class, $m), 'TournamentLock::')) {
                    $unguarded[] = $class->getShortName() . '::' . $name;
                }
            }
        }
        $this->assertSame([], $unguarded, 'Admin tasks that write without TournamentLock (add the guard, or list them in NOT_WRITING if they do not write)');
    }

    /** php -l does not see a missing import; a guard without it is a fatal error at the moment it should refuse. */
    public function testEveryCallerImportsTheLock(): void
    {
        $missing = [];
        foreach (array_merge(glob(dirname(__DIR__, 2) . '/admin/src/*/*.php'), glob(dirname(__DIR__, 2) . '/site/src/*/*.php')) as $file) {
            $src = file_get_contents($file);
            if (str_contains($src, 'TournamentLock::') && !str_contains($src, 'use Joomla\\Component\\Regforms\\Site\\Service\\TournamentLock;')
                && !str_contains($src, 'namespace Joomla\\Component\\Regforms\\Site\\Service;')) {
                $missing[] = basename($file);
            }
        }
        $this->assertSame([], $missing, 'Files that call TournamentLock without importing it');
    }

    public function testTablesGuardStoreAndDelete(): void
    {
        $missing = [];
        foreach (self::TABLES as $t) {
            $class = new \ReflectionClass('Joomla\\Component\\Regforms\\Administrator\\Table\\' . $t . 'Table');
            foreach (['store', 'delete'] as $method) {
                $m = $class->getMethod($method);
                if ($m->getDeclaringClass()->getName() !== $class->getName() || !str_contains(self::reach($class, $m), 'TournamentLock::')) {
                    $missing[] = $t . 'Table::' . $method;
                }
            }
        }
        $this->assertSame([], $missing, 'Tables that store or delete without TournamentLock');
    }
}
