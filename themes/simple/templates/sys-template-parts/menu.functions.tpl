{* Create the functions menu out of the menu array *}
{if count($menuFunctions) > 0}
    <ul class="nav admidio-menu-function-node">
        {foreach $menuFunctions as $menuItem}
            {if {array_key_exists array=$menuItem key="items"}}
                {* An entry with an own URL or a confirmation is a split button: the entry itself opens the URL
                   or asks for confirmation, the arrow opens the menu. *}
                {if $menuItem.url|substr:-1 !== '#' || isset($menuItem.dataMessage)}
                <li class="nav-item btn-group admidio-menu-function-split">
                    <a {include file='sys-template-parts/menu.functions.link.tpl' menuLink=$menuItem menuLinkClass='nav-link btn btn-primary'}>
                        <i class="{$menuItem.icon}"></i>{$menuItem.name}
                    </a>
                    <button type="button" class="nav-link btn btn-primary dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" aria-expanded="false"
                        aria-label="{$l10n->get('SYS_MORE')}" title="{$l10n->get('SYS_MORE')}"></button>
                {else}
                <li class="nav-item dropdown">
                    <a id="{$menuItem.id}" class="nav-link btn btn-primary dropdown-toggle{if !empty($menuItem.class)} {$menuItem.class|escape}{/if}" data-bs-toggle="dropdown" href="#" role="button" aria-expanded="false">
                        <i class="{$menuItem.icon}"></i>{$menuItem.name}
                    </a>
                {/if}
                    <ul class="dropdown-menu">
                        {foreach $menuItem.items as $subItem}
                            <li>
                                <a {include file='sys-template-parts/menu.functions.link.tpl' menuLink=$subItem menuLinkClass='dropdown-item icon-link'}>
                                    <i class="{$subItem.icon}"></i>{$subItem.name}
                                </a>
                            </li>
                        {/foreach}
                    </ul>
                </li>
            {else}
                <li class="nav-item">
                    <a {include file='sys-template-parts/menu.functions.link.tpl' menuLink=$menuItem menuLinkClass='nav-link btn btn-primary'}>
                        <i class="{$menuItem.icon}"></i>{$menuItem.name}
                        {if $menuItem.badgeCount > 0}
                            <span class="badge bg-light text-dark">{$menuItem.badgeCount}</span>
                        {/if}
                    </a>
                </li>
            {/if}
        {/foreach}
    </ul>
{/if}
