--[[
KOReader user patch: OPDS "tap to open"

Tap a book in an OPDS catalog -> download it in the preferred format and open it right away.
Long-press a book -> the original details/download dialog.

Install: copy this file to  <koreader>/patches/2-opds-tap-to-open.lua
  Kobo:   /mnt/onboard/.adds/koreader/patches/
  Kindle: /mnt/us/koreader/patches/
Then restart KOReader.
]]

-- ===== Settings =====
-- First format found in this order wins
local PREFERRED_FORMATS = { "epub", "pdf", "kepub", "mobi", "azw3", "fb2", "cbz", "txt" }
-- true  = always download again (newest version, ideal for notes that change)
-- false = open the local copy if it already exists (faster, works offline)
local ALWAYS_REDOWNLOAD = true
-- ====================

local userpatch = require("userpatch")

userpatch.registerPatchPluginFunc("opds", function()
    local OPDSBrowser = require("opdsbrowser")
    if OPDSBrowser._tap_to_open_patched then return end
    OPDSBrowser._tap_to_open_patched = true

    local lfs = require("libs/libkoreader-lfs")
    local InfoMessage = require("ui/widget/infomessage")
    local UIManager = require("ui/uimanager")

    local orig_showDownloads = OPDSBrowser.showDownloads
    local orig_onMenuHold = OPDSBrowser.onMenuHold

    local function pickAcquisition(self, item)
        local by_type = {}
        for _, acq in ipairs(item.acquisitions or {}) do
            -- skip page streams and "borrow" links
            if not acq.count and acq.type ~= "borrow" then
                local ft = self.getFiletype(acq)
                if ft then
                    ft = ft:lower()
                    by_type[ft] = by_type[ft] or acq
                end
            end
        end
        for _, ft in ipairs(PREFERRED_FORMATS) do
            if by_type[ft] then return by_type[ft], ft end
        end
    end

    -- Opens a downloaded file. KOReader 2026.07 has no file_read_now_callback: its "Read now"
    -- button (OPDS:showFileDownloadedDialog in main.lua) closes the catalog and opens the file
    -- through the plugin's UI, so do the same and only use file_read_now_callback where it exists.
    local function openNow(self, path)
        if self.file_read_now_callback then
            return self.file_read_now_callback(path)
        end
        local mgr = self._manager
        if mgr then mgr.last_downloaded_file = nil end
        if self.close_callback then self.close_callback() end
        local ui = mgr and mgr.ui
        if ui and ui.document then
            ui:switchDocument(path)
        elseif ui then
            ui:openFile(path)
        end
    end

    -- Tap on a book
    OPDSBrowser.showDownloads = function(self, item)
        local acq, ft = pickAcquisition(self, item)
        if not acq then
            return orig_showDownloads(self, item) -- nothing suitable: fall back to the normal dialog
        end
        local filename = self:getFileName(item)
        local local_path = self:getLocalDownloadPath(filename, ft, acq.href)

        if not ALWAYS_REDOWNLOAD and lfs.attributes(local_path) then
            return openNow(self, local_path)
        end

        UIManager:show(InfoMessage:new{ text = "Downloading…", timeout = 1 })
        UIManager:scheduleIn(1, function()
            self:downloadFile(local_path, acq.href,
                self.root_catalog_username, self.root_catalog_password,
                function(path) openNow(self, path) end) -- open as soon as the download succeeded
        end)
    end

    -- Long-press on a book: original dialog (formats, folder, filename, cover)
    OPDSBrowser.onMenuHold = function(self, item)
        if item and item.acquisitions and item.acquisitions[1] then
            orig_showDownloads(self, item)
            return true
        end
        return orig_onMenuHold(self, item)
    end
end)
