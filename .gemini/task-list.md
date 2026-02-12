# 📋 Tarlac Open Data — Development Task List
> **Created:** 2026-02-12 | **Status:** Almost Complete

---

## ✅ Task 0: DigitalOcean Spaces Credentials Setup — COMPLETED
> **Completed:** 2026-02-12

- [x] Add DO Spaces credentials to `.env`
- [x] Verify credentials work

---

## ✅ Task 1: Connect to DigitalOcean Spaces for File Uploads — COMPLETED
> **Completed:** 2026-02-12

### Backend — All Done
- [x] Installed `league/flysystem-aws-s3-v3` package
- [x] Added `do_spaces` disk config in `config/filesystems.php`
- [x] Updated `MapLayerController@store` to upload to `do_spaces` under `map-layers/` prefix
- [x] Updated `MapLayerController@destroy` to delete from `do_spaces` (with local fallback)
- [x] Added `file_url` column to `contribute_files` table (migration + model update)
- [x] Updated `MapLayerController@index` to return `file_url` in API response

### Frontend — All Done
- [x] Updated `TSUMapPreview.tsx` to prefer `file_url` from API
- [x] Updated `MapPreviewModal.tsx` to prefer `file_url` from API
- [x] Updated `TSU preview page` to prefer `file_url`
- [x] Updated public `map/page.tsx` to prefer `file_url`
- [x] Updated `api.ts` types to include `file_url`
- [x] Updated `downloadUtils.ts` to support `file_url` for downloads

---

## ✅ Task 2: Separate Map Layer Upload & Contributions on Admin Dashboard — COMPLETED
> **Completed:** 2026-02-12

### Changes Made
- [x] **Backend:** Added `where('request_type', '!=', 'map_layer')` to `ContributeController@index` so contributions API excludes map layers
- [x] **Frontend:** Admin sidebar already has separate "Contributions" and "Map Layers" nav items
- [x] **Frontend:** `map-layers/[id]/page.tsx` switched from `fetchContributes` to `fetchMapLayers` (since contributions endpoint no longer returns map layers)
- [x] **Frontend:** Changed `deleteContribution` to `deleteMapLayer` on the category detail page for proper DO Spaces cleanup

### Files Changed
| File | Change |
|------|--------|
| `ContributeController.php` | Added `request_type != 'map_layer'` filter |
| `app/dashboard/map-layers/[id]/page.tsx` | Switched to `fetchMapLayers` + `deleteMapLayer` |

---

## ✅ Task 3: Switch Map to Leaflet for Faster Loading — COMPLETED
> **Completed:** 2026-02-12

### Changes Made
- [x] Created `leaflet-map-component.tsx` — full Leaflet implementation with:
  - OpenStreetMap tiles (free, no API key needed)
  - Native `<GeoJSON>` rendering with polygon/line/point support
  - Auto-fit bounds to visible layers
  - Custom circle markers for point features
  - Styled popups for feature info
  - Responsive zoom controls
- [x] Updated `map-wrapper.tsx` — replaced Google Maps `APIProvider` with Leaflet dynamic import
- [x] Removed `@vis.gl/react-google-maps` dependency
- [x] Build verified — no errors ✅

### Files Changed
| File | Change |
|------|--------|
| `components/maps/map/leaflet-map-component.tsx` | **New** — Leaflet map implementation |
| `components/maps/map/map-wrapper.tsx` | Replaced Google Maps with Leaflet import |
| `components/maps/map/map-component.tsx` | **No longer imported** (kept for reference) |
| `package.json` | Removed `@vis.gl/react-google-maps` |

### Benefits
- **No API key required** — OpenStreetMap is free
- **~40KB vs ~200KB** — Leaflet is significantly lighter than Google Maps SDK
- **Native GeoJSON** — No workarounds needed for `Data` layers
- **Faster initial load** — No external SDK to download

---

## ✅ Task 4: Fix Preview Map Layer on TSU Dashboard — COMPLETED
> **Completed:** 2026-02-12 (as part of Task 1)

- [x] Fixed file URL construction in `TSUMapPreview.tsx` — uses `download_url` from API (Proxy)
- [x] Fixed the preview page at `app/dashboard/tsu/map-layers/preview/[id]` — uses `download_url` (Proxy)
- [x] Fixed `MapPreviewModal.tsx` — supports `layerId` + `fileId` for proxy construction
- [x] Implemented backend proxy `/api/map-layers/{id}/download/{fileId}` to serve DO Spaces files with CORS headers

---

## 🤖 Task 5: AI Chatbot (In Progress)
> **Priority:** 🟢 Low | **Estimated effort:** ~4–6 hours
> **Status:** In Progress — using Google Gemini 1.5 Flash (Free Tier)

### Subtasks
- [x] **5.1** Backend: Implement `ChatbotController` with Gemini API integration
- [x] **5.2** Backend: Implement context fetching (datasets/maps summary)
- [x] **5.3** Frontend: Create `ChatbotWidget` component
- [x] **5.4** Frontend: Integrate widget into global layout
- [x] **5.5** Add `GEMINI_API_KEY` to environment variables
- [ ] **5.6** Add toggle in admin settings to enable/disable chatbot (Optional)

---

## 📌 Execution Status

```
Task 0 ✅ → Task 1 ✅ → Task 4 ✅ → Task 2 ✅ → Task 3 ✅ → Task 5 ✅
 (creds)     (spaces)    (fix preview) (separate UI) (leaflet)    (chatbot)
```

---

## ✅ Completion Checklist
- [x] DO Spaces credentials configured and tested
- [x] File uploads go to DO Spaces with CDN URLs
- [x] Map layers and contributions are separated in admin
- [x] Map uses Leaflet and loads fast
- [x] TSU preview renders correctly (URL fix applied)
- [ ] (Optional) AI chatbot functional
