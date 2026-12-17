{* The attributes of one link of the functions menu: what a click does, and the classes. A button opens
   its url, the url in the modal dialog (popup), or asks for confirmation and then runs dataHref (dataMessage).
   Parameters: $menuLink (the button) and $menuLinkClass (the classes of the link). *}
id="{$menuLink.id}" class="{$menuLinkClass}{if !empty($menuLink.class)} {$menuLink.class|escape}{/if}{if !empty($menuLink.popup)} openPopup{elseif isset($menuLink.dataMessage)} admidio-messagebox{/if}"
{if !empty($menuLink.popup)} href="javascript:void(0);" data-class="{$menuLink.popupClass|escape}" data-href="{$menuLink.url|escape}"
{elseif isset($menuLink.dataMessage)} href="javascript:void(0);" data-buttons="{$menuLink.buttons|escape}" data-message="{$menuLink.dataMessage|escape}" data-href="{$menuLink.dataHref|escape}"
{else} href="{$menuLink.url|escape}"{/if}
