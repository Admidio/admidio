<?php

namespace Admidio\Tests\Integration\Installation;

use Admidio\Menu\Entity\MenuEntry;
use Admidio\Menu\ValueObject\MenuNode;
use Admidio\Tests\Support\DatabaseTestCase;

/**
 * Tests that the menu entries of plugins lead to the new plugin folder after the update (#2401).
 */
class PluginMenuUrlUpdateTest extends DatabaseTestCase
{
    /**
     * @return array<string,array{0: string, 1: string}>
     */
    public static function urlsBeforeUpdate(): array
    {
        return [
            'path within Admidio' => ['/adm_plugins/legacy/index.php?mode=1', '/plugins/legacy/index.php?mode=1'],
            'full URL' => ['https://www.example.org/adm_plugins/legacy/index.php', 'https://www.example.org/plugins/legacy/index.php'],
            'module' => ['/modules/plugins.php', '/modules/plugins.php'],
        ];
    }

    /**
     * @dataProvider urlsBeforeUpdate
     */
    public function testUpdateMovesMenuUrlToNewPluginFolder(string $url, string $expectedUrl): void
    {
        $menuId = $this->createEntry($url);
        $this->runStep('update_5_1.xml', '40');
        $this->assertSame($expectedUrl, $this->urlOf($menuId));

        // the steps that repair updated installations must not change a correct URL
        $this->runStep('update_6_0.xml', '515');
        $this->runStep('update_6_1.xml', '10');
        $this->assertSame($expectedUrl, $this->urlOf($menuId));
    }

    /**
     * @return array<string,array{0: string, 1: string}>
     */
    public static function repairSteps(): array
    {
        return [
            'update to 6.0' => ['update_6_0.xml', '515'],
            'update to 6.1' => ['update_6_1.xml', '10'],
        ];
    }

    /**
     * @dataProvider repairSteps
     */
    public function testUpdateRepairsMenuUrlWithoutLeadingSlash(string $file, string $stepId): void
    {
        $menuId = $this->createEntry('plugins/legacy/index.php');
        $this->runStep($file, $stepId);
        $this->assertSame('/plugins/legacy/index.php', $this->urlOf($menuId));

        $this->runStep($file, $stepId);
        $this->assertSame('/plugins/legacy/index.php', $this->urlOf($menuId));

        $menuNode = new MenuNode('legacy', 'Legacy');
        $menuNode->addItem('legacy', 'Legacy', $this->urlOf($menuId), 'puzzle');
        $this->assertSame(ADMIDIO_URL . '/plugins/legacy/index.php', $menuNode->getAllItems()['legacy']['url']);
    }

    private function createEntry(string $url): int
    {
        $sql = 'SELECT men_id FROM ' . TBL_MENU . ' WHERE men_name_intern = ?';
        $parentId = (int) $this->getDatabase()->queryPrepared($sql, ['extensions'])->fetchColumn();

        $entry = new MenuEntry($this->getDatabase());
        $entry->setValue('men_men_id_parent', $parentId);
        $entry->setValue('men_name', 'Legacy');
        $entry->save();

        // written directly, so that the entity cannot change the URL of the old installation
        $sql = 'UPDATE ' . TBL_MENU . ' SET men_url = ? WHERE men_id = ?';
        $this->getDatabase()->queryPrepared($sql, [$url, (int) $entry->getValue('men_id')]);

        return (int) $entry->getValue('men_id');
    }

    private function urlOf(int $menuId): string
    {
        $sql = 'SELECT men_url FROM ' . TBL_MENU . ' WHERE men_id = ?';

        return (string) $this->getDatabase()->queryPrepared($sql, [$menuId])->fetchColumn();
    }

    private function runStep(string $file, string $id): void
    {
        $xml = simplexml_load_file(ADMIDIO_PATH . '/install/db_scripts/' . $file);
        $step = $xml->xpath('step[@id="' . $id . '"]');
        $this->assertCount(1, $step);
        $this->getDatabase()->query(str_replace('%PREFIX%', TABLE_PREFIX, (string) $step[0]));
    }
}
