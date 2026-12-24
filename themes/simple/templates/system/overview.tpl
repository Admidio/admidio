{include 'sys-template-parts/plugins.crashed.tpl'}
<div class="admidio-overview-grid admidio-overview-columns-{$overviewColumns} mb-5">
    {foreach $overviewWidgets as $widget}
        <div class="admidio-overview-plugin admidio-overview-width-{$widget.width}" id="admidio-plugin-{$widget.id}">
            <div class="card admidio-card h-100 m-0">
                <div class="card-body">
                    {$widget.html nofilter}
                </div>
            </div>
        </div>
    {/foreach}
</div>
