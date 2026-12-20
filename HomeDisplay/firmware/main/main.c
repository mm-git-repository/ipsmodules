#include "homedisplay.h"
#include "camjpeg.h"
#include "serial_menu.h"

#include <stdlib.h>
#include <string.h>

#include "cJSON.h"
#include "esp_heap_caps.h"
#include "esp_log.h"
#include "esp_spiffs.h"
#include "esp_system.h"
#include "esp_task_wdt.h"
#include "nvs_flash.h"

#include "freertos/FreeRTOS.h"
#include "freertos/task.h"

static const char *TAG = "main";

/* JSON-Bäume (Layout, Zustand) ins PSRAM legen, damit internes SRAM für DMA/WLAN/Tasks frei bleibt. */
static void *cjson_psram_malloc(size_t size)
{
    void *ptr = heap_caps_malloc(size, MALLOC_CAP_SPIRAM | MALLOC_CAP_8BIT);
    return ptr ? ptr : malloc(size);
}

static void cjson_psram_free(void *ptr)
{
    heap_caps_free(ptr);
}

void app_main(void)
{
    cJSON_Hooks json_hooks = {
        .malloc_fn = cjson_psram_malloc,
        .free_fn = cjson_psram_free,
    };
    cJSON_InitHooks(&json_hooks);
    homedisplay_jpeg_init();

    esp_err_t error = nvs_flash_init();
    if (error == ESP_ERR_NVS_NO_FREE_PAGES || error == ESP_ERR_NVS_NEW_VERSION_FOUND) {
        ESP_ERROR_CHECK(nvs_flash_erase());
        ESP_ERROR_CHECK(nvs_flash_init());
    }
    esp_vfs_spiffs_conf_t storage = {
        .base_path = "/storage",
        .partition_label = "storage",
        .max_files = 8,
        .format_if_mount_failed = true,
    };
    if (esp_vfs_spiffs_register(&storage) != ESP_OK) {
        ESP_LOGW(TAG, "Bildspeicher konnte nicht eingebunden werden");
    }
    homedisplay_serial_console_init();

    /* Task-Watchdog: 60 s (Layout/Bilder können länger brauchen). IDF initialisiert oft schon. */
    esp_task_wdt_config_t watchdog = {.timeout_ms = 60000, .idle_core_mask = 0, .trigger_panic = true};
    if (esp_task_wdt_reconfigure(&watchdog) == ESP_ERR_INVALID_STATE) {
        esp_task_wdt_init(&watchdog);
    }

    esp_lcd_panel_handle_t panel = NULL;
    esp_lcd_touch_handle_t touch = NULL;
    ESP_ERROR_CHECK(homedisplay_board_init(&panel, &touch));
    homedisplay_ui_init(panel, touch);
    ESP_LOGI(TAG, "Firmware %s, Reset-Grund %d, Speicher intern %u KB (Block %u KB), PSRAM %u KB (Block %u KB)",
             HOMEDISPLAY_FIRMWARE_VERSION, (int) esp_reset_reason(),
             (unsigned) (heap_caps_get_free_size(MALLOC_CAP_INTERNAL) / 1024),
             (unsigned) (heap_caps_get_largest_free_block(MALLOC_CAP_INTERNAL) / 1024),
             (unsigned) (heap_caps_get_free_size(MALLOC_CAP_SPIRAM) / 1024),
             (unsigned) (heap_caps_get_largest_free_block(MALLOC_CAP_SPIRAM) / 1024));
    homedisplay_ui_status("Start\nFirmware " HOMEDISPLAY_FIRMWARE_VERSION);
    homedisplay_serial_boot_window(8000);

    int64_t rtc_time = 0;
    if (homedisplay_rtc_read(&rtc_time) == ESP_OK) {
        homedisplay_ui_set_time(rtc_time);
    }

    if (CONFIG_HOMEDISPLAY_BOOT_TEST_SECONDS > 0) {
        homedisplay_ui_test_pattern(true);
    }

    char ssid[33];
    char password[65];
    homedisplay_nvs_get("ssid", ssid, sizeof(ssid));
    homedisplay_nvs_get("pass", password, sizeof(password));
    if (ssid[0] == '\0' && strlen(CONFIG_HOMEDISPLAY_WIFI_SSID) > 0) {
        snprintf(ssid, sizeof(ssid), "%s", CONFIG_HOMEDISPLAY_WIFI_SSID);
        snprintf(password, sizeof(password), "%s", CONFIG_HOMEDISPLAY_WIFI_PASSWORD);
    }
    if (ssid[0] == '\0') {
        homedisplay_ui_status("Einrichtung\nSerial: m + Enter oder Setup-WLAN");
        if (homedisplay_serial_run_menu(false)) {
            esp_restart();
        }
        homedisplay_provision_start();
        return;
    }
    char wlan_line[96];
    snprintf(wlan_line, sizeof(wlan_line), "WLAN verbinden\n%s", ssid);
    homedisplay_ui_status(wlan_line);
    /* Vor dem WLAN-Start: der Client-Task braucht 12 KB zusammenhängenden internen RAM, den das WLAN danach
       zerteilt. Er wartet ohnehin in seiner Schleife, bis das WLAN steht. */
    homedisplay_client_start();
    homedisplay_wifi_start(ssid, password);
}
