# LH Geocoding

Network-level address autocomplete for LocalHero, powered by the [Nominatim](https://nominatim.org/) geocoding API (OpenStreetMap data). Provides a shared proxy endpoint, transient cache, xProfile field registration, and coordinate storage across a WordPress Multisite network.

## Overview

Members can look up and select their address using an autocomplete field on their BuddyPress profile edit page. Structured address components (street, suburb, state, postcode, country) are populated automatically on selection. Resolved coordinates (lat/lng) are stored in network-level user meta for use by other plugins such as heatmaps and proximity search.

All Nominatim requests are made server-side, so member address data never leaves your infrastructure in browser requests. A shared transient cache avoids duplicate upstream calls across subsites.

## Requirements

- WordPress Multisite
- BuddyPress with xProfile component active
- PHP 8.0+
- Outbound HTTP to `nominatim.openstreetmap.org` from your server

## Installation

1. Upload the `lh-geocoding` folder to `/wp-content/plugins/`
2. Network-activate the plugin from **Network Admin → Plugins**
3. Each subsite will automatically have the **Address** xProfile field group and fields created on the first profile edit page load

## Architecture

### Network level

The Nominatim proxy lives at the network level. All subsites share:

- A single outbound User-Agent identifying the platform (`LHGeocoding/1.0 (lhero.org)`)
- A shared transient cache keyed on query string + bias parameters (`lh_geo_{md5}`)
- Cache TTL of 24 hours
- Network user meta for resolved coordinates (`lh_geo_lat`, `lh_geo_lng`, `lh_geo_display`)

### Per-site

Each subsite has its own:

- REST endpoint at `/wp-json/lh-geocoding/v1/search`
- Search bias configuration (country codes, optional viewbox)
- xProfile field group and fields (standard BuddyPress site-level storage)

The per-site REST endpoint delegates to the shared network function, so caching and rate limiting are always enforced centrally.

## REST Endpoint

```
GET /wp-json/lh-geocoding/v1/search?q={query}
```

**Authentication:** requires a logged-in user (nonce via `X-WP-Nonce` header).

**Response:** JSON array of up to 5 normalised address results:

```json
[
  {
    "display_name": "123 Smith Street, Fitzroy VIC 3065, Australia",
    "lat": -37.7963,
    "lng": 144.9784,
    "street": "123 Smith Street",
    "suburb": "Fitzroy",
    "state": "Victoria",
    "postcode": "3065",
    "country": "Australia",
    "country_code": "au"
  }
]
```

## xProfile Fields

The plugin registers the following fields under the **Address** group on each subsite:

| Field | Purpose |
|---|---|
| Address Lookup | Visible autocomplete input |
| Street Address | Populated on selection |
| Suburb | Populated on selection |
| State | Populated on selection |
| Postcode | Populated on selection |
| Country | Populated on selection |

Field registration is idempotent — existing fields are not modified or duplicated.

## User Meta

On profile save, resolved coordinates are written to user meta at the network level (main site's `usermeta` table):

| Key | Value |
|---|---|
| `lh_geo_lat` | Latitude (float) |
| `lh_geo_lng` | Longitude (float) |
| `lh_geo_display` | Human-readable display address (string) |

Storing on the main site makes these available for network-wide queries without `switch_to_blog`.

## Per-site Configuration

Search bias can be configured per site via site options. Set these with WP-CLI or a settings page:

| Option | Default | Description |
|---|---|---|
| `lh_geocoding_countrycodes` | `au` | ISO country code filter |
| `lh_geocoding_viewbox` | _(empty)_ | Bounding box `x1,y1,x2,y2` to bias results |
| `lh_geocoding_bounded` | _(empty)_ | Set to `1` to restrict results to viewbox |

Example — restrict a subsite to Victorian addresses:

```php
update_option( 'lh_geocoding_viewbox', '140.9617,-39.1596,149.9763,-33.9806' );
update_option( 'lh_geocoding_bounded', '1' );
```

## Nominatim Usage Policy

This plugin complies with the [Nominatim Usage Policy](https://operations.osmfoundation.org/policies/nominatim/):

- All requests are made server-side with a valid identifying User-Agent
- Results are cached to avoid repeated identical queries
- Default search is restricted to Australia (`countrycodes=au`)
- No personal data is transmitted in query strings (queries are address strings only, not associated with named individuals)

For high-volume deployments consider self-hosting Nominatim with an Australian OSM data extract.

## File Structure

```
lh-geocoding/
├── lh-geocoding.php          # Main plugin file, network activation
├── includes/
│   └── profile-save.php      # Handles hidden geo inputs on profile form submit
├── assets/
│   ├── lh-geocoding.js       # Autocomplete UI, debounced fetch, field population
│   └── lh-geocoding.css      # Dropdown styles
└── README.md
```

## Changelog

### 1.0.0
- Initial release
- Nominatim proxy with shared transient cache
- Per-site REST endpoint with bias configuration
- xProfile Address field group registration
- Autocomplete JS with keyboard navigation
- Network-level coordinate user meta storage
