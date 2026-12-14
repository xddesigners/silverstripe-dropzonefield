<% if $IncludeScripts %>
    <% require javascript("xddesigners/silverstripe-dropzonefield:client/dist/js/ssdropzonefield.js") %>
    <% require css("xddesigners/silverstripe-dropzonefield:client/dist/styles/ssdropzonefield.css") %>
<% end_if %>
<div class="dropzone">
    <div class="dz-message" data-dz-message>
        <span><%t XD\DropzoneField\Forms\DropzoneField.DZMessage 'Drop files here to upload' %></span>
    </div>
</div>
<input $AttributesHTML />
<div class="dropzone-items" hidden>
    <%-- Empty value: lets the form save an empty field after all files were removed. --%>
    <input type="hidden" name="{$Name.ATT}[Files][]" value="" />
    <% loop $Items %>
        <input type="hidden" name="{$Up.Name.ATT}[Files][]" value="$ID.ATT" />
    <% end_loop %>
</div>
