<?php
namespace Admidio\UI\Presenter;

use Admidio\Hooks\Hooks;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Language;
use Admidio\Infrastructure\Utils\SecurityUtils;
use Admidio\Menu\ValueObject\MenuNode;
use Admidio\Preferences\Service\PreferencesService;
use Admidio\UI\Component\PageExtensions;
use Admidio\UI\Theme\CompiledTemplates;
use Admidio\UI\Theme\ThemeSmarty;
use Admidio\UI\Theme\ThemeTemplateGuard;
use Smarty\Smarty;

/**
 * @brief Creates an Admidio specific complete HTML page with the template engine Smarty.
 *
 * This class creates an HTML page with head and body and integrates some Admidio
 * specific elements like CSS files, JavaScript files, and JavaScript code. The class is derived
 * from the Smarty class. It provides a method to add new HTML data to the page and also set or
 * choose the necessary template files. The generated page will automatically integrate the
 * chosen theme. You can also create an HTML reduces page without a menu header and footer
 * information.
 *
 * **Code example**
 * ```
 * // create a simple HTML page with some text
 * $page = PagePresenter::withHtmlIDAndHeadline('adm_example');
 * $page->addJavascriptFile(ADMIDIO_URL . FOLDER_LIBS . '/jquery/jquery.min.js');
 * $page->setHeadline('A simple HTML page');
 * $page->addHtml('<strong>This is a simple HTML page!</strong>');
 * $page->show();
 * ```
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class PagePresenter
{
    /**
     * @var Smarty An object of the Smarty template engine.
     */
    protected Smarty $smarty;
    /**
     * @var string The id of the HTML page that will be set within the <body> tag.
     */
    protected string $id = '';
    /**
     * @var string The title for the HTML page and the headline for the Admidio content.
     */
    protected string $title = '';
    /**
     * @var bool Per default, the content of the page is limited to a width of 1000 px. If you want to have a full-width page, then set this flag to true.
     */
    protected bool $fullWidth = false;
    /**
     * @var string UUID of an object that represents the page. The data shown on the page will belong to this object.
     */
    protected string $objectUUID = '';
    /**
     * @var string Additional header that could not be set with the other methods. This content will be added to the head of the HTML page without parsing.
     */
    protected string $header = '';
    /**
     * @var string The main headline for the HTML page.
     */
    protected string $headline = '';
    /**
     * @var string Contains the custom HTML of the current page. This will be added to the default HTML of each page.
     */
    protected string $pageContent = '';
    /**
     * @var MenuNode An object that represents all functions of the current page that should be shown in the menu of this page
     */
    protected MenuNode $menuNodePageFunctions;
    /**
     * @var array<int,string> An array with all necessary cascading style sheets files for the HTML page.
     */
    protected array $cssFiles = array();
    /**
     * @var array<int,string> An array with all necessary JavaScript files for the HTML page.
     */
    protected array $jsFiles = array();
    /**
     * @var array<int|string,string> An array with all necessary rss files for the HTML page.
     */
    protected array $rssFiles = array();
    /**
     * @var bool A flag that indicates if the page should be styled in print mode, then no colors will be shown
     */
    protected bool $printView = false;
    /**
     * @var string Contains the custom JavaScript of the current page. This will be added to the header part of the page.
     */
    protected string $javascriptContent = '';
    /**
     * @var string Contains the custom JavaScript of the current page that should be executed after a page load. This will be added to the header part of the page.
     */
    protected string $javascriptContentExecute = '';
    /**
     * @var bool If set to true, then a page without a header menu and sidebar menu will be created. The main template file will be index_inline.tpl
     */
    protected bool $modeInline = false;
    /**
     * @var string Name of an additional template file that should be loaded within the current page.
     */
    protected string $templateFile = '';
    /**
     * @var bool The Flag that will be responsible for a back button with the url to the previous page will be shown.
     */
    protected bool $showBackLink = false;
    /**
     * @var bool Whether page_title and page_headline have already been dispatched. A caller that
     * needs the filtered text before show() runs - to build an export filename or an embedded
     * document's title, for example - asks through getFilteredTitle()/getFilteredHeadline() instead
     * of reading the raw text, and show() then finds the work already done instead of doing it again.
     */
    protected bool $textFiltered = false;

    /**
     * Static method which will return an instance of the PagePresenter. The HTML ID of the page will be set and
     * optional the headline of the page.
     * @param string $htmlID The HTML ID of the current page.
     * @param string $headline A string that contains the headline for the page that will be shown in the <h1> tag
     *                         and also set the title of the page.
     * @throws Exception
     */
    public static function withHtmlIDAndHeadline(string $htmlID, string $headline = ''): PagePresenter
    {
        $instance = new self();
        $instance->setHtmlID($htmlID);
        $instance->setHeadline($headline);
        return $instance;
    }

    /**
     * Constructor creates the page object and initializes all parameters.
     * @param string $objectUUID UUID of an object that represents the page. The data shown on the page will belong
     *                           to this object.
     * @throws Exception
     */
    public function __construct(string $objectUUID = '')
    {
        global $gSettingsManager;

        $this->menuNodePageFunctions = new MenuNode('admidio-menu-page-functions');

        $this->objectUUID = $objectUUID;
        $this->showBackLink = true;

        $this->smarty = $this->createSmartyObject();
        $this->assignBasicSmartyVariables();

        if (is_object($gSettingsManager) && $gSettingsManager->has('system_browser_update_check')
        && $gSettingsManager->getBool('system_browser_update_check')) {
            $this->addJavascriptFile(ADMIDIO_URL . FOLDER_LIBS . '/browser-update/browser-update.js');
        }
    }

    /**
     * Adds a cascading style sheets file to the HTML page.
     * @param string $cssFile The url with the filename or the relative path (starting in the root folder of Admidio) of the CSS file.
     */
    public function addCssFile(string $cssFile): void
    {
        if (!in_array($cssFile, $this->cssFiles, true)) {
            if (str_starts_with($cssFile, 'http')) {
                $this->cssFiles[] = $cssFile;
            } else {
                $this->cssFiles[] = $this->getDebugOrMinFilepath($cssFile);
            }
        }
    }

    /**
     * Adds an RSS file to the HTML page.
     * @param string $rssFile The url with the filename of the rss file.
     * @param string $title   (optional) Set a title. This is the name of the feed and will be shown when adding the rss feed.
     */
    public function addRssFile(string $rssFile, string $title = ''): void
    {
        if ($title !== '') {
            $this->rssFiles[$title] = $rssFile;
        } elseif (!in_array($rssFile, $this->rssFiles, true)) {
            $this->rssFiles[] = $rssFile;
        }
    }

    /**
     * Adds a JavaScript file to the HTML page.
     * @param string $jsFile The url with the filename or the relative path (starting in the root folder of Admidio) of the JavaScript file.
     */
    public function addJavascriptFile(string $jsFile): void
    {
        if (!in_array($jsFile, $this->jsFiles, true)) {
            if (str_starts_with($jsFile, 'http')) {
                $this->jsFiles[] = $jsFile;
            } else {
                $this->jsFiles[] = $this->getDebugOrMinFilepath($jsFile);
            }
        }
    }

    /**
     * Adds the script and the styles of the tree view (system/js/tree-view.js) to the page, e.g. for the folder
     * tree of the documents and files module or a tree select field of a form. The styles are taken from the
     * current theme or, if the theme has no file css/tree-view.css, from the fallback theme. The modification time is
     * part of the url, so the browser loads a changed file at once.
     */
    public function addTreeViewFiles(): void
    {
        $this->addSystemComponentFiles('tree-view');
    }

    /**
     * Adds the script and the styles of a handle that changes the width of a pane (system/js/resizable-pane.js) to
     * the page, e.g. for the folder tree sidebar of the documents and files module. The styles are taken from the
     * current theme or, if the theme has no file css/resizable-pane.css, from the fallback theme.
     */
    public function addResizablePaneFiles(): void
    {
        $this->addSystemComponentFiles('resizable-pane');
    }

    /**
     * Adds the script system/js/<name>.js and the styles css/<name>.css of the current theme or, if the theme
     * doesn't have the file, of the fallback theme to the page. If the fallback theme is an older custom theme that
     * doesn't have the file either, the styles of the theme simple are used. The modification time is part of the url,
     * so the browser loads a changed file at once.
     * @param string $name Name of the script and the stylesheet without extension, e.g. tree-view.
     */
    private function addSystemComponentFiles(string $name): void
    {
        $cssFile = '/css/' . $name . '.css';
        $cssPath = getThemedFile($cssFile);
        $cssUrl = getThemedFileUrl($cssFile);
        if (!is_file($cssPath)) {
            $cssPath = ADMIDIO_PATH . FOLDER_THEMES . '/simple' . $cssFile;
            $cssUrl = ADMIDIO_URL . FOLDER_THEMES . '/simple' . $cssFile;
        }
        if (is_file($cssPath)) {
            $this->addCssFile($cssUrl . '?v=' . filemtime($cssPath));
        }
        $jsFile = '/js/' . $name . '.js';
        $this->addJavascriptFile(ADMIDIO_URL . FOLDER_SYSTEM . $jsFile . '?v=' . filemtime(ADMIDIO_PATH . FOLDER_SYSTEM . $jsFile));
    }

    /**
     * Adds any JavaScript content to the page. The JavaScript will be added in the order you call this method.
     * @param string $javascriptCode       A valid JavaScript code that will be added to the header of the page.
     * @param bool $executeAfterPageLoad (optional) If set to **true**, the JavaScript code will be executed after
     *                                     the page is fully loaded.
     */
    public function addJavascript(string $javascriptCode, bool $executeAfterPageLoad = false): void
    {
        if ($executeAfterPageLoad) {
            $this->javascriptContentExecute .= $javascriptCode. "\n";
        } else {
            $this->javascriptContent .= $javascriptCode. "\n";
        }
    }

    /**
     * Add content to the header segment of an HTML page.
     * @param string $header Content for the HTML header segment.
     */
    public function addHeader(string $header): void
    {
        $this->header .= $header;
    }

    /**
     * Adds any HTML content to the page. The content will be added in the order
     * you call this method. The first call will place the content at the top of
     * the page. The second call below the first etc.
     * @param string $html A valid HTML code that will be added to the page.
     */
    public function addHtml(string $html): void
    {
        $this->pageContent .= $html;
    }


    /**
     * Adds HTML content from a Smarty template file. Therefore, the template file will be fetched and
     * the HTML content will be added to the page content.
     * @param string $template Template name with a relative template path that should be fetched.
     * @throws \Smarty\Exception
     */
    public function addHtmlByTemplate(string $template): void
    {
        $this->pageContent .= $this->smarty->fetch($template);
    }

    /**
     * Add a new menu item to the page menu part. This is only the menu that will show functions of the
     * current page. The menu header will automatically the name of the page. If a dropdown menu item should
     * be created, then $parentMenuItemId must be set to each entry of the dropdown. If a badge should
     * be shown at this menu item, then set the $badgeCount.
     * @param string $id .         ID of the menu item that will be the HTML id of the <a> tag
     * @param string $name Name of the menu node that will be shown in the menu
     * @param string $url The url of this menu item that will be called if someone clicks the menu item
     * @param string $icon An icon that will be shown together with the name in the menu
     * @param string $parentMenuItemId The id of the parent item to which this item will be added.
     * @param int $badgeCount If set > 0 than a small badge with the number will be shown after the menu item name
     * @param string $description An optional description of the menu node that could be shown in some output cases
     * @param array<string,mixed> $options Optional behaviour of the button, with the keys **class**, **popup**,
     *                                     **popupClass**, **dataMessage**, **dataHref** and **buttons** as
     *                                     described for the filter **page_function_items** in PageExtensions,
     *                                     e.g. `array('popup' => true)` to open the url in the modal dialog.
     * @throws Exception
     */
    public function addPageFunctionsMenuItem(string $id, string $name, string $url, string $icon, string $parentMenuItemId = '', int $badgeCount = 0, string $description = '', array $options = array()): void
    {
        $this->menuNodePageFunctions->addItem($id, $name, $url, $icon, $parentMenuItemId, $badgeCount, $description, $options);
    }

    /**
     * This method adds a specific template file of the themes folder to the current page. The default
     * template will be loaded, and this file will be included after the main page content.
     * @param string $templateFile The name of the template file in the templates folder of
     *                             the current theme that should be loaded within the current page.
     */
    public function addTemplateFile(string $templateFile): void
    {
        $this->templateFile = $templateFile;
    }

    /**
     * This method adds a specific template folder to the current page. The default
     * template will be loaded, and this file will be included after the main page content.
     * @param string $templateFolder The name of the template folder that should be added to the template folder list.
     */
    public function addTemplateFolder(string $templateFolder): void
    {
        $this->smarty->addTemplateDir($templateFolder);
    }

    /**
     * Checks if the provided color string is a valid hex color format.
     * @param string $color Color string to check.
     * @return bool True if valid hex color, false otherwise.
     */
    private static function isValidHexColor(string $color): bool
    {
        return (bool) preg_match('/^#([a-fA-F0-9]{6})$/', $color);
    }

    /**
     * Public method to assign new variables to the Smarty template of the PagePresenter.
     * @return void
     * @throws Exception
     */
    private function assignBasicSmartyVariables(): void
    {
        global $gDebug, $gCurrentOrganization, $gCurrentUser, $gValidLogin, $gL10n, $gSettingsManager,
               $gSetCookieForDomain, $gCurrentSession;

        $urlImprint = '';
        $urlDataProtection = '';

        $this->smarty->assign('languageIsoCode', $gL10n->getLanguageIsoCode());
        $this->smarty->assign('id', $this->id);
        $this->smarty->assign('title', $this->title);
        $this->smarty->assign('headline', $this->headline);
        $this->smarty->assign('currentOrganization', $gCurrentOrganization);
        $organizationName = $gCurrentOrganization->getValue('org_longname');
        $this->smarty->assign('organizationName', $organizationName);
        $this->smarty->assign(
            'organizationNameWords',
            preg_split('/\s+/u', trim($organizationName), -1, PREG_SPLIT_NO_EMPTY) ?: array($organizationName)
        );
        $this->smarty->assign('urlAdmidio', ADMIDIO_URL);
        $this->smarty->assign('coreJavascriptVersion', max(
            filemtime(ADMIDIO_PATH . FOLDER_SYSTEM . '/js/common_functions.js'),
            filemtime(ADMIDIO_PATH . FOLDER_SYSTEM . '/js/page-load.js')
        ));
        $this->smarty->assign('urlTheme', THEME_URL);
        if (defined('THEME_FALLBACK_URL')) {
            $this->smarty->assign('urlThemeFallback', THEME_FALLBACK_URL);
        } else {
            $this->smarty->assign('urlThemeFallback', '');
        }
        $this->smarty->assign('csrfToken', $gCurrentSession->getCsrfToken());

        $this->smarty->assign('currentUser', $gCurrentUser);
        $this->smarty->assign('validLogin', $gValidLogin);
        $this->smarty->assign('debug', $gDebug);
        $this->smarty->assign('registrationEnabled', $gSettingsManager->getBool('registration_module_enabled'));

        // Design variables
        $this->smarty->assign('additionalStylesFile', $gSettingsManager->getString('theme_additional_styles_file'));
        $this->smarty->assign('logoFile', $gSettingsManager->getString('theme_logo_file'));
        $this->smarty->assign('logoFileMaxHeight', $gSettingsManager->getString('theme_logo_file_max_height'));
        $this->smarty->assign('faviconFile', $gSettingsManager->getString('theme_favicon_file'));
        $this->smarty->assign('admidioHeadline', Language::translateIfTranslationStrId($gSettingsManager->getString('theme_admidio_headline')));

        $styles = '';
        $color_primary = $gSettingsManager->getString('theme_color_primary');
        if ($color_primary && $this->isValidHexColor($color_primary)) {
            $styles .= '    --bs-primary: ' . $color_primary . ";\n";
            $styles .= '    --bs-primary-rgb: ' . hexdec(substr($color_primary, 1, 2)) . ', ' . hexdec(substr($color_primary, 3, 2)) . ', ' . hexdec(substr($color_primary, 5, 2)) . ";\n";
        }
        $color_secondary = $gSettingsManager->getString('theme_color_secondary');
        if ($color_secondary && $this->isValidHexColor($color_secondary)) {
            $styles .= '    --bs-secondary: ' . $color_secondary . ";\n";
            $styles .= '    --bs-secondary-rgb: ' . hexdec(substr($color_secondary, 1, 2)) . ', ' . hexdec(substr($color_secondary, 3, 2)) . ', ' . hexdec(substr($color_secondary, 5, 2)) . ";\n";
        }
        $color_tertiary = $gSettingsManager->getString('theme_color_tertiary');
        if ($color_tertiary && $this->isValidHexColor($color_tertiary)) {
            $styles .= '    --bs-tertiary: ' . $color_tertiary . ";\n";
            $styles .= '    --bs-tertiary-rgb: ' . hexdec(substr($color_tertiary, 1, 2)) . ', ' . hexdec(substr($color_tertiary, 3, 2)) . ', ' . hexdec(substr($color_tertiary, 5, 2)) . ";\n";
        }
        $color_text = $gSettingsManager->getString('theme_color_text');
        if ($color_text && $this->isValidHexColor($color_text)) {
            $styles .= '    --bs-body-color: ' . $color_text . ";\n";
        }
        $color_background = $gSettingsManager->getString('theme_color_background');
        if ($color_background && $this->isValidHexColor($color_background)) {
            $styles .= '    --bs-body-bg: ' . $color_background . ";\n";
        }
        if (!empty($styles)) {
            $this->smarty->assign('additionalStyles', ":root {\n$styles};");
        }
        $this->smarty->assign('themeColorPrimary', ($color_primary && $this->isValidHexColor($color_primary)) ? $color_primary : '#349aaa');


        // add imprint and data protection
        if ($gSettingsManager->has('system_url_imprint') && strlen($gSettingsManager->getString('system_url_imprint')) > 0) {
            $urlImprint = $gSettingsManager->getString('system_url_imprint');
        }
        if ($gSettingsManager->has('system_url_data_protection') && strlen($gSettingsManager->getString('system_url_data_protection')) > 0) {
            $urlDataProtection = $gSettingsManager->getString('system_url_data_protection');
        }
        $this->smarty->assign('urlImprint', $urlImprint);
        $this->smarty->assign('urlDataProtection', $urlDataProtection);
        $this->smarty->assign('cookieNote', $gSettingsManager->getBool('system_cookie_note'));
        $pwaEnabled = $gSettingsManager->has('system_pwa_enabled') ? $gSettingsManager->getBool('system_pwa_enabled') : true;
        $this->smarty->assign('pwaEnabled', $pwaEnabled);

        // show cookie note
        if ($gSettingsManager->has('system_cookie_note') && $gSettingsManager->getBool('system_cookie_note')) {
            $this->smarty->assign('cookieDomain', DOMAIN);
            $this->smarty->assign('cookiePrefix', COOKIE_PREFIX);

            if ($gSetCookieForDomain) {
                $this->smarty->assign('cookiePath', '/');
            } else {
                $this->smarty->assign('cookiePath', ADMIDIO_URL_PATH . '/');
            }

            if ($gSettingsManager->has('system_url_data_protection') && strlen($gSettingsManager->getString('system_url_data_protection')) > 0) {
                $this->smarty->assign('cookieDataProtectionUrl', '"href": "'. $gSettingsManager->getString('system_url_data_protection') .'", ');
            } else {
                $this->smarty->assign('cookieDataProtectionUrl', '');
            }
        }

        // add a translation object
        $this->smarty->assign('l10n', $gL10n);
        $this->smarty->assign('settings', $gSettingsManager);
    }

    /**
     * Public method to assign new variables to the Smarty template of the PagePresenter.
     * @param string $variable Name of the variable within the Smarty template.
     * @param mixed $value Value of the variable.
     * @return void
     */
    public function assignSmartyVariable(string $variable, mixed $value): void
    {
        $this->smarty->assign($variable, $value);
    }

    /**
     * Create an object of the template engine Smarty. This object uses the template folder of the
     * current theme. All cacheable and compilable files will be stored in the templates folder
     * of **adm_my_files**. With a custom theme, a template of the theme that does not work with this
     * version of Admidio is replaced by the template of the fallback theme (see ThemeSmarty).
     * @return Smarty Returns the initialized Smarty object.
     * @throws Exception
     */
    public static function createSmartyObject(): Smarty
    {
        $smartyObject = new ThemeSmarty();

        try {
            // initialize php template engine smarty
            if (defined('THEME_PATH')) {
                $smartyObject->setTemplateDir(THEME_PATH . '/templates/');
            }
            if (defined('THEME_FALLBACK_PATH')) {
                $smartyObject->addTemplateDir(THEME_FALLBACK_PATH . '/templates/');
            }
            if (self::hasCustomTheme()) {
                $smartyObject->enableThemeFallback(basename(THEME_PATH), THEME_PATH . '/templates/', THEME_FALLBACK_PATH . '/templates/');
            }

            $smartyObject->setCacheDir(ADMIDIO_PATH . FOLDER_DATA . '/templates/cache/');
            $smartyObject->setCompileDir(ADMIDIO_PATH . FOLDER_DATA . CompiledTemplates::DIRECTORY);
            $smartyObject->registerPlugin('function', 'array_key_exists', 'Admidio\Infrastructure\Plugins\Smarty::arrayKeyExists');
            $smartyObject->registerPlugin('function', 'string_contains', 'Admidio\Infrastructure\Plugins\Smarty::stringContains');
            $smartyObject->registerPlugin('function', 'is_translation_string_id', 'Admidio\Infrastructure\Plugins\Smarty::isTranslationStringID');
            $smartyObject->registerPlugin('function', 'get_themed_file', 'Admidio\Infrastructure\Plugins\Smarty::smarty_tag_getThemedFile');
            $smartyObject->registerPlugin('function', 'version_compare', 'Admidio\Infrastructure\Plugins\Smarty::versionCompare');
            $smartyObject->registerPlugin('function', 'list_actions', 'Admidio\UI\Component\ListActions::smartyFunction');
            return $smartyObject;
        } catch (\Smarty\Exception $e) {
            throw new Exception($e->getMessage());
        }
    }

    /**
     * The method will return the filename. If you are in debug mode, then it will return the
     * not minified version of the filename, otherwise it will return the minified version.
     * Therefore, you must provide 2 versions of the file. One with a **min** before the file extension
     * and one version without the **min**.
     * @param string $filepath Filename of the NOT minified file.
     * @return string Returns the filename in dependence of the debug mode.
     */
    private function getDebugOrMinFilepath(string $filepath): string
    {
        global $gDebug;

        $fileInfo = pathinfo($filepath);
        $filename = basename($fileInfo['filename'], '.min');

        $filepathDebug = '/' . $fileInfo['dirname'] . '/' . $filename . '.'     . $fileInfo['extension'];
        $filepathMin   = '/' . $fileInfo['dirname'] . '/' . $filename . '.min.' . $fileInfo['extension'];

        if ((!$gDebug && is_file(ADMIDIO_PATH . $filepathMin)) || !is_file(ADMIDIO_PATH . $filepathDebug)) {
            return ADMIDIO_URL . $filepathMin;
        }

        return ADMIDIO_URL . $filepathDebug;
    }

    /**
     * Returns the content of the page. Menu, page header and page footer will not be returned.
     * Just the specific content of the page.
     * @return string Returns the HTML of the page content.
     */
    public function getPageContent(): string
    {
        return $this->pageContent;
    }

    /**
     * Returns the headline of the current Admidio page. This is the text of the <h1> tag from the page.
     * @return string Returns the headline of the current Admidio page.
     */
    public function getHeadline(): string
    {
        return $this->headline;
    }

    /**
     * Add page-specific JavaScript files, CSS files or RSS files to the header. Also, specific header
     * information will also be added
     * @return string HTML string with all additional header information
     */
    public function getHtmlAdditionalHeader(): string
    {
        return $this->header;
    }

    /**
     * Returns the Smarty template object.
     * @return Smarty Returns the Smarty template object.
     */
    public function getSmartyTemplate(): Smarty
    {
        return $this->smarty;
    }

    /**
     * Returns the title of the HTML page.
     * @return string Returns the title of the HTML page.
     */
    public function getTitle(): string
    {
        return $this->title;
    }

    /**
     * Dispatch page_title and page_headline exactly once, however many times this is called and
     * whether it runs before or after show(): the same guarantee finalize() gives a form's elements.
     * @return void
     */
    private function filterText(): void
    {
        if ($this->textFiltered) {
            return;
        }
        $this->textFiltered = true;

        $this->title = Hooks::applyTypedFilters('page_title', $this->title, $this);
        $this->headline = Hooks::applyTypedFilters('page_headline', $this->headline, $this);
    }

    /**
     * Returns the title of the page after page_title has run. Call this instead of getTitle() when
     * the filtered text is needed before show() - to build an export filename or the title of an
     * embedded document, for example.
     * @return string Returns the filtered title of the HTML page.
     */
    public function getFilteredTitle(): string
    {
        $this->filterText();

        return $this->title;
    }

    /**
     * Returns the headline of the page after page_headline has run. See getFilteredTitle().
     * @return string Returns the filtered headline of the HTML page.
     */
    public function getFilteredHeadline(): string
    {
        $this->filterText();

        return $this->headline;
    }

    /**
     * If this method is called than the backlink to the previous page will not be shown.
     */
    public function hideBackLink(): void
    {
        $this->showBackLink = false;
    }

    /**
     * Per default, the content of the page is limited to a width of 1000 px. If you want to have a full-width
     * page, then you can call this method.
     * @return void
     */
    public function setContentFullWidth(): void
    {
        $this->fullWidth = true;
    }

    /**
     * Set the h1 headline of the current HTML page. If the title of the page
     * was not set until now, then this will also be the title.
     * @param string $headline A string that contains the headline for the page.
     * @return void
     * @throws Exception
     */
    public function setHeadline(string $headline): void
    {
        if ($this->title === '') {
            $this->setTitle($headline);
        }

        if(isset($this->menuNodePageFunctions)) {
            $this->menuNodePageFunctions->setName($headline);
        }
        $this->headline = $headline;
        if(isset($this->smarty)) {
            $this->smarty->assign('title', $this->title);
            $this->smarty->assign('headline', $this->headline);
        }
    }


    /**
     * Set the HTML ID of the current HTML page. It is written into the **id** attribute of the body
     * element and it is the stable name of the page for the **page_before_render** hook.
     *
     * The value is handed to the template here, the same way setHeadline() does it: the basic
     * variables are assigned in the constructor, and every caller sets the ID afterwards.
     * @param string $htmlID The HTML ID of the current page.
     * @return void
     */
    public function setHtmlID(string $htmlID): void
    {
        $this->id = $htmlID;

        if (isset($this->smarty)) {
            $this->smarty->assign('id', $this->id);
        }
    }

    /**
     * @return string Returns the HTML ID of the page, its stable name in the page hooks.
     */
    public function getHtmlID(): string
    {
        return $this->id;
    }

    /** If set to true, then a page without a header menu and sidebar menu will be created.
     *  The main template file will be **index.reduced.tpl** instead of index.tpl.
     */
    public function setInlineMode(): void
    {
        $this->modeInline = true;
    }

    /**
     * Set the title of the HTML page that will be shown in the <title> tag.
     * @param string $title A string that contains the title for the page.
     * @return void
     * @throws Exception
     */
    public function setTitle(string $title): void
    {
        global $gCurrentOrganization;

        if(isset($gCurrentOrganization)) {
            if ($title === '') {
                $this->title = $gCurrentOrganization->getValue('org_longname');
            } else {
                $this->title = $gCurrentOrganization->getValue('org_longname') . ' - ' . $title;
            }
        } else {
            $this->title = $title;
        }
    }

    /**
     * If print mode is set, then the reduced template file **index.reduced.tpl** will be loaded with
     * a print-specific CSS file **print.css**. All styles will be more print-compatible and are
     * only black, gray and white.
     * @return void
     */
    public function setPrintMode(): void
    {
        $this->setInlineMode();
        $this->printView = true;
    }

    /**
     * Returns true if the page is shown in print mode.
     * @return bool Returns **true** if the print mode was set with **setPrintMode()**.
     */
    public function isPrintMode(): bool
    {
        return $this->printView;
    }

    /**
     * This method will set all variables for the Smarty engine and then send the whole HTML
     * content also to the template engine, which will generate the HTML page.
     * Call this method if you have finished your page layout.
     */
    public function show(): void
    {
        global $gSettingsManager, $gLayoutReduced, $gMenu, $gNavigation, $gValidLogin;

        // The page is finished. The two texts that name it can still be changed, and
        // page_before_render is the last point at which anything can be added to it; everything the
        // three of them touch is handed to the template below, so nothing has to be assigned twice.
        $this->filterText();
        Hooks::doAction('page_before_render', $this);

        // What plugins add to the frame of the page: header bar, profile menu and notices (the buttons
        // below the headline follow further down). The reduced layout has no frame, so the plugins are
        // not asked for it.
        $hasFrame = !$this->modeInline && !$gLayoutReduced;
        $this->smarty->assign('headerItems', $hasFrame ? PageExtensions::getHeaderItems($this) : array());
        $this->smarty->assign('userMenuItems', $hasFrame && $gValidLogin ? PageExtensions::getUserMenuItems($this) : array());
        $this->smarty->assign('pageNotices', $hasFrame ? array_merge(self::getThemeNotices(), PageExtensions::getNotices($this)) : array());

        $this->smarty->assign('id', $this->id);
        $this->smarty->assign('title', $this->title);
        $this->smarty->assign('headline', $this->headline);

        $hasPreviousUrl = false;

        // if there is more than 1 url in the stack than show the back button
        if ($this->showBackLink && $gNavigation->count() > 1) {
            $hasPreviousUrl = true;
        }

        // disallow iFrame integration from other domains to avoid clickjacking attacks
        header('X-Frame-Options: SAMEORIGIN');

        $this->smarty->assign('additionalHeaderData', $this->getHtmlAdditionalHeader());
        $this->smarty->assign('javascriptContent', $this->javascriptContent);
        $this->smarty->assign('javascriptContentExecuteAtPageLoad', $this->javascriptContentExecute);

        $this->smarty->assign('navigationStack', $gNavigation->getStack());
        $this->smarty->assign('hasPreviousUrl', $hasPreviousUrl);
        $this->smarty->assign('printView', $this->printView);
        $this->smarty->assign('menuNavigation', $gMenu->getAllMenuItems());
        $this->smarty->assign('menuFunctions', $hasFrame
            ? PageExtensions::getFunctionItems($this, $this->menuNodePageFunctions->getAllItems())
            : $this->menuNodePageFunctions->getAllItems());
        $this->smarty->assign('templateFile', $this->templateFile);
        $this->smarty->assign('content', $this->pageContent);
        // An administrator is told about a new release of Admidio that the last update check found.
        // The version comes from the update information of the Admidio server.
        $this->smarty->assign('availableUpdate', $gValidLogin && PreferencesService::canManageUpdateAndBackups()
            ? SecurityUtils::encodeHTML((new PreferencesService())->getAvailableUpdate()) : '');
        $this->smarty->assign('availableUpdateUrl', ADMIDIO_URL . FOLDER_INSTALLATION . '/core-update/index.php');
        $this->smarty->assign('rssFeeds', $this->rssFiles);
        $this->smarty->assign('cssFiles', $this->cssFiles);
        $this->smarty->assign('javascriptFiles', $this->jsFiles);

        if ($this->fullWidth) {
            $this->smarty->assign('contentClass', 'admidio-max-content');
        } else {
            $this->smarty->assign('contentClass', '');
        }

        try {
            if ($this->modeInline || $gLayoutReduced) {
                $this->smarty->display('index.reduced.tpl');
            } else {
                $this->smarty->display('index.tpl');
            }
        } catch (\Smarty\Exception $exception) {
            echo self::templateErrorMessage($exception);
        } catch (\Exception $e) {
            echo $e->getMessage();
        }
    }

    /**
     * Whether the current theme is a custom theme, that is, a theme with another theme as its
     * fallback theme.
     * @return bool Returns true if the theme and the fallback theme differ.
     */
    private static function hasCustomTheme(): bool
    {
        return defined('THEME_PATH') && defined('THEME_FALLBACK_PATH') && realpath(THEME_PATH) !== realpath(THEME_FALLBACK_PATH);
    }

    /**
     * The notice that tells an administrator which templates of the current theme do not work with
     * this version of Admidio. Nobody else can do anything about them, so everybody else gets nothing.
     * @return array<int,array{id: string, html: string, type: string}> Returns the notice in the format of PageExtensions, or an empty list.
     * @throws Exception
     */
    private static function getThemeNotices(): array
    {
        global $gCurrentUser, $gValidLogin, $gSettingsManager, $gL10n;

        if (!$gValidLogin || !isset($gCurrentUser) || !$gCurrentUser->isAdministrator() || !self::hasCustomTheme()) {
            return array();
        }

        $html = self::brokenThemeTemplatesHtml($gSettingsManager->getString('theme'), $gSettingsManager->getString('theme_fallback'));
        if ($html === '') {
            return array();
        }

        return array(array(
            'id' => 'theme_templates',
            'type' => 'warning',
            'html' => $html . '<a href="' . SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/preferences.php', array('panel' => 'design'))
                . '">' . $gL10n->get('SYS_THEME_CHECK_IN_PREFERENCES') . '</a>'
        ));
    }

    /**
     * The HTML that lists the templates of a theme that do not work with this version of Admidio:
     * those the fallback theme replaces and those it cannot replace.
     * @param string $theme The name of the theme.
     * @param string $fallbackTheme The name of the fallback theme.
     * @return string Returns the HTML, or an empty string if no template of the theme is broken.
     * @throws Exception
     */
    public static function brokenThemeTemplatesHtml(string $theme, string $fallbackTheme): string
    {
        global $gL10n;

        $lists = array('SYS_THEME_TEMPLATES_REPLACED' => array(), 'SYS_THEME_TEMPLATES_NOT_REPLACED' => array());
        foreach (ThemeTemplateGuard::getBrokenTemplates($theme, $fallbackTheme) as $template => $entry) {
            $lists[$entry['replaced'] ? 'SYS_THEME_TEMPLATES_REPLACED' : 'SYS_THEME_TEMPLATES_NOT_REPLACED'][]
                = '<li><code>' . SecurityUtils::encodeHTML($template) . '</code>: <small>' . SecurityUtils::encodeHTML($entry['error']) . '</small></li>';
        }

        $html = '';
        foreach ($lists as $text => $items) {
            if ($items !== array()) {
                $html .= '<p class="mb-1">' . $gL10n->get($text, array(SecurityUtils::encodeHTML($theme))) . '</p><ul>' . implode('', $items) . '</ul>';
            }
        }

        return $html;
    }

    /**
     * Log a template error and return the message that replaces the page. If the failing template
     * belongs to a custom theme, the message names the theme and the template file and explains how
     * an administrator can repair it; otherwise it reports a general template error. The technical
     * message of Smarty follows in both cases.
     * @param \Smarty\Exception $exception The exception Smarty threw while rendering the page.
     * @return string Returns the HTML of the message.
     */
    public static function templateErrorMessage(\Smarty\Exception $exception): string
    {
        global $gL10n, $gLogger, $gSettingsManager;

        $theme = isset($gSettingsManager) ? $gSettingsManager->getString('theme') : '';
        $templateFile = '';
        if (defined('THEME_PATH') && defined('THEME_FALLBACK_PATH') && realpath(THEME_PATH) !== realpath(THEME_FALLBACK_PATH)) {
            // a compiler exception carries the path of the template file that could not be compiled
            $themeTemplates = str_replace('\\', '/', THEME_PATH) . '/templates/';
            $failedFile = str_replace('\\', '/', $exception->getFile());
            if (str_starts_with($failedFile, $themeTemplates)) {
                $templateFile = substr($failedFile, strlen($themeTemplates));
            }
        }

        if (isset($gLogger)) {
            $gLogger->error('TEMPLATE: ' . $exception->getMessage(), array('theme' => $theme, 'template' => $templateFile));
        }

        if ($templateFile !== '') {
            $message = $gL10n->get('SYS_THEME_TEMPLATE_INCOMPATIBLE', array(SecurityUtils::encodeHTML($templateFile), SecurityUtils::encodeHTML($theme)));
        } else {
            $message = $gL10n->get('SYS_TEMPLATE_ERROR');
        }

        return '<p>' . $message . '</p><p><small>' . SecurityUtils::encodeHTML($exception->getMessage()) . '</small></p>';
    }
}
