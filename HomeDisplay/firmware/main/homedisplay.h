#pragma once

#include <stdbool.h>
#include <stdint.h>

#include "esp_err.h"
#include "esp_lcd_panel_ops.h"
#include "esp_lcd_touch.h"

#define HOMEDISPLAY_FIRMWARE_VERSION "0.6.92"
#define HOMEDISPLAY_LCD_H_RES 1024
#define HOMEDISPLAY_LCD_V_RES 600

typedef void (*homedisplay_action_fn)(const char *tile_id, const char *action_id, int value);

/* Board: Display, Touch, Backlight, RTC PCF85063 */
esp_err_t homedisplay_board_init(esp_lcd_panel_handle_t *panel, esp_lcd_touch_handle_t *touch);
void homedisplay_board_backlight(bool on);
esp_err_t homedisplay_rtc_read(int64_t *unix_time);
esp_err_t homedisplay_rtc_write(int64_t unix_time);

/* UI */
void homedisplay_ui_init(esp_lcd_panel_handle_t panel, esp_lcd_touch_handle_t touch);
void homedisplay_ui_status(const char *text);
void homedisplay_ui_set_pairing_code(const char *code);
void homedisplay_ui_setup_progress(const char *detail);
/* Hinweiszeile auf dem Startbildschirm (Update-Stand). Leerer Text blendet sie aus. */
void homedisplay_ui_set_boot_note(const char *text);
void homedisplay_ui_apply_layout(const char *json);
bool homedisplay_ui_layout_ready(void);
void homedisplay_ui_apply_config(const char *json);
void homedisplay_ui_apply_state(const char *json);
/* Kamerakachel der gezeigten Seite. has_frame meldet, ob schon ein Bild im Speicher liegt. */
bool homedisplay_ui_camera_wanted(const char *tile_id, bool *has_frame);
/* Dekodiert ein JPEG im Speicher und zeigt es ohne Datei auf der Kachel. */
bool homedisplay_ui_show_camera_jpeg(const char *tile_id, const uint8_t *jpeg, size_t length);
void homedisplay_ui_refresh_image(const char *tile_id, const char *file);
void homedisplay_ui_set_time(int64_t unix_time);
void homedisplay_ui_set_action(homedisplay_action_fn callback);
void homedisplay_ui_set_online(bool online, int rssi);
void homedisplay_ui_lock(bool locked);
void homedisplay_ui_test_pattern(bool on);
bool homedisplay_ui_busy(void);
bool homedisplay_ui_page_visible(void);
bool homedisplay_ui_take_refresh(void);
void homedisplay_ui_flush_persisted(void);
uint32_t homedisplay_ui_frames(void);
/* Beleuchtung und Ausschaltfenster als JSON-Teil ohne äußere Klammern. */
void homedisplay_ui_light_json(char *out, size_t length);

/* Netzwerk */
void homedisplay_wifi_start(const char *ssid, const char *password);
bool homedisplay_wifi_connected(void);
void homedisplay_provision_start(void);

/* Adapter-Client und OTA */
void homedisplay_client_start(void);
void homedisplay_client_reload_layout(void);
esp_err_t homedisplay_ota_run(const char *url, const char *token, const char *sha256_hex, const char *signature_b64, int *progress);

/* NVS-Zugriff für alle Module */
void homedisplay_nvs_set(const char *key, const char *value);
void homedisplay_nvs_get(const char *key, char *value, size_t length);
