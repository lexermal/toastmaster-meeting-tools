--[[
KOReader user patch: open an OPDS catalog when KOReader starts

On app start (in the file browser) the OPDS catalog list opens and the catalog named
CATALOG_TITLE is opened right away. Close it with X to get back to the file browser.
Only on start: closing a book or the catalog later does not open it again.

Install: copy this file to <koreader>/patches/2-opds-autostart.lua and restart KOReader.
Needs "Start with: file browser" (Settings > ... > Start with), which is the default.
]]

-- ===== Settings =====
-- Title of the catalog as shown in the OPDS catalog list. nil = only show the list.
local CATALOG_TITLE = "tm test"
-- ====================

local UIManager = require("ui/uimanager")

-- "2-" patches run before the file browser exists, so wait until the main loop has started.
UIManager:nextTick(function()
    local FileManager = require("apps/filemanager/filemanager")
    local fm = FileManager.instance
    local opds = fm and fm.opds
    if not opds then return end -- started in a book, or the OPDS plugin is disabled

    opds:onShowOPDSCatalog()
    local browser = opds.opds_browser
    if not (browser and CATALOG_TITLE) then return end

    for _, server in ipairs(browser.servers or {}) do
        if server.title == CATALOG_TITLE then
            -- Same fields the catalog list builds for each server (buildRootEntry in opdsbrowser.lua).
            browser:onMenuSelect({
                text       = server.title,
                url        = server.url,
                username   = server.username,
                password   = server.password,
                raw_names  = server.raw_names,
                searchable = server.url and server.url:match("%%s") and true or false,
                sync       = server.sync,
            })
            return
        end
    end
end)
