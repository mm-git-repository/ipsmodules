#include "homedisplay.h"
#include "serial_menu.h"

#include "cJSON.h"
#include "esp_crt_bundle.h"
#include "esp_heap_caps.h"
#include "esp_http_client.h"
#include "esp_log.h"
#include "esp_mac.h"
#include "esp_ota_ops.h"
#include "esp_random.h"
#include "esp_system.h"
#include "esp_task_wdt.h"
#include "esp_timer.h"
#include "esp_wifi.h"
#include "mdns.h"

#include "freertos/FreeRTOS.h"
#include "freertos/queue.h"
#include "freertos/semphr.h"
#include "freertos/task.h"
#include "esp_rom_crc.h"

#include "esp_spiffs.h"

#include <dirent.h>
#include <errno.h>
#include <stdio.h>
#include <string.h>
#include <sys/stat.h>

static const char *TAG = "client";

#define LAYOUT_CACHE "/storage/layout.json"
#define CONFIG_CACHE "/storage/config.json"
#define STATE_CACHE "/storage/state.json"

typedef struct {
    char tile[40];
    char action[40];
    int value;
} action_message_t;
static char base_url[160];
static char token[40];
static char pairing_code[8];
static volatile bool layout_reload_now;
static char layout_sha[80];
static void remember(const char *key, const char *value);

void homedisplay_client_reload_layout(void)
{
    layout_sha[0] = '\0';
    remember("layout_sha", "");
    layout_reload_now = true;
}
static char config_sha[80];
static char firmware_sha[80];
static char firmware_signature[700];
static char firmware_version[24];
static char update_error[80];
static char rollback_reason[80];
static int last_http_status;
static esp_err_t last_transport_error;
static char last_command[24];
static bool update_requested;
static bool firmware_newer;
static bool update_after_boot = true;
static int boot_update_attempts;
static int64_t next_firmware_check;
static int firmware_check_minutes = 60;
static int progress;
static int state_interval = 3;
static int idle_interval = 15;
static int camera_live_fps = 3;
static bool camera_live = false;
static int manifest_interval_sec = 60;
static int maintenance_from = 3;
static int maintenance_to = 5;
static int last_seq = -1;
static int failures;
static int64_t adapter_now;
static int64_t adapter_now_at;
static int64_t last_success_at;
static int64_t started_at;
static bool layout_held;
static bool pending_verify;
static bool online;
static int64_t state_cache_at;
static QueueHandle_t actions;

static void remember(const char *key, const char *value)
{
    homedisplay_nvs_set(key, value);
}

static void recall(const char *key, char *value, size_t length)
{
    homedisplay_nvs_get(key, value, length);
}

static bool write_cache(const char *path, const char *content)
{
    char temp[64];
    snprintf(temp, sizeof(temp), "%s.part", path);
    FILE *file = fopen(temp, "w");
    if (!file) return false;
    size_t length = strlen(content);
    bool ok = fwrite(content, 1, length, file) == length;
    fclose(file);
    if (!ok) {
        remove(temp);
        return false;
    }
    remove(path);
    return rename(temp, path) == 0;
}

static bool read_cache(const char *path, char *buffer, size_t length)
{
    FILE *file = fopen(path, "r");
    if (!file) return false;
    size_t read = fread(buffer, 1, length - 1, file);
    fclose(file);
    buffer[read] = '\0';
    return read > 0;
}

static int rssi_now(void)
{
    wifi_ap_record_t info;
    if (esp_wifi_sta_get_ap_info(&info) != ESP_OK) return 0;
    return info.rssi;
}

static void set_online(bool is_online)
{
    if (is_online) last_success_at = esp_timer_get_time();
    if (is_online != online) {
        if (is_online) {
            ESP_LOGI(TAG, "Adapter erreichbar");
        } else {
            ESP_LOGI(TAG, "Adapter nicht erreichbar");
        }
    }
    online = is_online;
    homedisplay_ui_set_online(is_online, rssi_now());
}

static void trim_base_url(void)
{
    size_t length = strlen(base_url);
    while (length > 0 && base_url[length - 1] == '/') {
        base_url[--length] = '\0';
    }
}

static void configure_http_client(esp_http_client_config_t *config, const char *url)
{
    memset(config, 0, sizeof(*config));
    config->url = url;
    config->timeout_ms = 12000;
    if (strncmp(url, "https://", 8) == 0) {
#if CONFIG_HOMEDISPLAY_TLS_INSECURE
        config->crt_bundle_attach = NULL;
        config->skip_cert_common_name_check = true;
#else
        config->crt_bundle_attach = esp_crt_bundle_attach;
#endif
    }
}

static esp_err_t request_to_base(const char *base, const char *path, const char *method, const char *body, char *response, size_t response_length)
{
    if (!homedisplay_wifi_connected()) {
        return ESP_ERR_WIFI_NOT_CONNECT;
    }
    char url[280];
    snprintf(url, sizeof(url), "%s%s", base, path);
    esp_http_client_config_t config;
    configure_http_client(&config, url);
    /* Zustand und Layout enthalten Diagramme; der Server braucht dafür länger als für ein Manifest. */
    if (strncmp(path, "/v1/state", 9) == 0 || strncmp(path, "/v1/layout", 10) == 0) {
        config.timeout_ms = 20000;
    }
    int64_t request_started = esp_timer_get_time();
    esp_http_client_handle_t client = esp_http_client_init(&config);
    if (!client) {
        return ESP_ERR_NO_MEM;
    }
    esp_http_client_set_method(client, strcmp(method, "POST") == 0 ? HTTP_METHOD_POST : HTTP_METHOD_GET);
    bool use_auth = token[0] != '\0' && strcmp(path, "/v1/hello") != 0;
    if (use_auth) {
        char header[64];
        snprintf(header, sizeof(header), "Bearer %s", token);
        esp_http_client_set_header(client, "Authorization", header);
    }
    if (body) {
        esp_http_client_set_header(client, "Content-Type", "application/json");
    }
    esp_task_wdt_reset();
    esp_err_t error = esp_http_client_open(client, body ? strlen(body) : 0);
    last_transport_error = error;
    last_http_status = 0;
    if (error == ESP_OK && body) {
        esp_http_client_write(client, body, strlen(body));
    }
    if (error == ESP_OK) {
        int64_t header_result = esp_http_client_fetch_headers(client);
        int status = esp_http_client_get_status_code(client);
        last_http_status = status;
        int total = 0;
        if (header_result < 0 || status <= 0) {
            /* Ohne Kopfzeilen kein Body: früher galt das als Erfolg mit leerer Antwort. */
            ESP_LOGW(TAG, "Keine Antwort auf %s %s (Kopfzeilen %lld, Status %d, %d ms)", method, path,
                     (long long) header_result, status, (int) ((esp_timer_get_time() - request_started) / 1000));
            error = header_result == -ESP_ERR_HTTP_EAGAIN ? ESP_ERR_TIMEOUT : ESP_FAIL;
            response[0] = '\0';
            esp_http_client_close(client);
            esp_http_client_cleanup(client);
            return error;
        }
        while (total < (int) response_length - 1) {
            esp_task_wdt_reset();
            int chunk = esp_http_client_read(client, response + total, response_length - 1 - total);
            if (chunk < 0) {
                ESP_LOGW(TAG, "Lesefehler auf %s %s nach %d Byte (Fehler %d, %d ms)", method, path, total, chunk,
                         (int) ((esp_timer_get_time() - request_started) / 1000));
                error = ESP_FAIL;
                break;
            }
            if (chunk == 0) {
                break;
            }
            total += chunk;
        }
        bool truncated = false;
        if (error == ESP_OK && total >= (int) response_length - 1) {
            char extra;
            int more = esp_http_client_read(client, &extra, 1);
            truncated = more > 0;
        }
        response[total < 0 ? 0 : total] = '\0';
        if (error == ESP_OK && truncated) {
            ESP_LOGW(TAG, "Antwort abgeschnitten %s (%d Byte)", path, total);
            error = ESP_ERR_INVALID_SIZE;
        }
        if (error == ESP_OK && status == 401) {
            ESP_LOGW(TAG, "Token abgelehnt (%s)", path);
            token[0] = '\0';
            remember("token", "");
            error = ESP_ERR_INVALID_STATE;
        } else if (error == ESP_OK && status >= 400) {
            ESP_LOGW(TAG, "HTTP %d auf %s: %.120s", status, path, response);
            error = ESP_FAIL;
        }
    } else {
        ESP_LOGW(TAG, "Transportfehler %s %s: %s", method, url, esp_err_to_name(error));
    }
    esp_http_client_close(client);
    esp_http_client_cleanup(client);
    return error;
}

static esp_err_t request(const char *path, const char *method, const char *body, char *response, size_t response_length)
{
    trim_base_url();
    if (base_url[0] == '\0') {
        return ESP_ERR_INVALID_STATE;
    }
    esp_err_t error = request_to_base(base_url, path, method, body, response, response_length);
    if (error == ESP_OK) {
        return ESP_OK;
    }
    if (strncmp(base_url, "https://", 8) == 0) {
        char http_base[160];
        snprintf(http_base, sizeof(http_base), "http://%s", base_url + 8);
        size_t http_len = strlen(http_base);
        while (http_len > 0 && http_base[http_len - 1] == '/') {
            http_base[--http_len] = '\0';
        }
        ESP_LOGI(TAG, "HTTPS fehlgeschlagen, versuche HTTP: %s", http_base);
        error = request_to_base(http_base, path, method, body, response, response_length);
        if (error == ESP_OK) {
            snprintf(base_url, sizeof(base_url), "%s", http_base);
            remember("base", base_url);
        }
    }
    return error;
}

static void discover(void)
{
    mdns_result_t *results = NULL;
    if (mdns_query_ptr("_homedisplay", "_tcp", 3000, 4, &results) != ESP_OK || !results) return;
    mdns_result_t *item = results;
    while (item) {
        if (item->txt) {
            for (int index = 0; index < item->txt_count; index++) {
                if (strcmp(item->txt[index].key, "url") == 0 && item->txt[index].value) {
                    snprintf(base_url, sizeof(base_url), "%s", item->txt[index].value);
                    remember("base", base_url);
                }
            }
        }
        item = item->next;
    }
    mdns_query_results_free(results);
}

static void ensure_pairing_code(void);
static void ui_setup(const char *detail);

static void ui_request_error(const char *step, const char *path)
{
    char detail[320];
    if (last_http_status > 0) {
        snprintf(detail, sizeof(detail), "%s\nHTTP %d auf %s\n%s", step, last_http_status, path, base_url);
    } else {
        snprintf(detail, sizeof(detail), "%s\n%s\n%s\nHook bis .../hook/homedisplay", step,
                 esp_err_to_name(last_transport_error), base_url);
    }
    ui_setup(detail);
}

static void ui_setup(const char *detail)
{
    ensure_pairing_code();
    homedisplay_ui_set_pairing_code(pairing_code);
    homedisplay_ui_setup_progress(detail);
}

static void ensure_pairing_code(void)
{
    if (pairing_code[0] != '\0') {
        return;
    }
    static const char alphabet[] = "ABCDEFGHJKLMNPQRSTUVWXYZ23456789";
    uint8_t mac[6];
    esp_read_mac(mac, ESP_MAC_WIFI_STA);
    uint32_t hash = ((uint32_t) mac[0] << 24) | ((uint32_t) mac[1] << 16) | ((uint32_t) mac[2] << 8) | (uint32_t) mac[3];
    hash ^= ((uint32_t) mac[4] << 8) | (uint32_t) mac[5];
    hash ^= hash << 13;
    hash ^= hash >> 17;
    hash ^= hash << 5;
    for (int index = 0; index < 6; index++) {
        pairing_code[index] = alphabet[hash % 32];
        hash /= 32;
    }
    pairing_code[6] = '\0';
}

static void pair_until_token(void)
{
    ensure_pairing_code();
    homedisplay_ui_set_pairing_code(pairing_code);
    ui_setup("Starte Kopplung\nWarte auf WLAN ...");
    char body[96];
    char response[512];
    snprintf(body, sizeof(body), "{\"code\":\"%s\",\"firmware\":\"" HOMEDISPLAY_FIRMWARE_VERSION "\"}", pairing_code);
    char last_detail[160] = {0};
    while (token[0] == '\0') {
        esp_task_wdt_reset();
        if (!homedisplay_wifi_connected()) {
            if (strcmp(last_detail, "wlan") != 0) {
                ui_setup("WLAN verbinden ...\nSSID und Passwort prüfen");
                strcpy(last_detail, "wlan");
            }
        } else if (base_url[0] == '\0') {
            if (strcmp(last_detail, "mdns") != 0) {
                ui_setup("WLAN verbunden\nSuche Dienst (mDNS) ...");
                strcpy(last_detail, "mdns");
            }
            discover();
        } else if (request("/v1/hello", "POST", body, response, sizeof(response)) != ESP_OK) {
            if (strcmp(last_detail, "hello_fail") != 0) {
                ui_request_error("Server-Antwort fehlgeschlagen", "/v1/hello");
                strcpy(last_detail, "hello_fail");
            }
        } else {
            cJSON *root = cJSON_Parse(response);
            const char *status = cJSON_GetStringValue(cJSON_GetObjectItem(root, "status"));
            const char *received = cJSON_GetStringValue(cJSON_GetObjectItem(root, "token"));
            if (status && strcmp(status, "paired") == 0 && received) {
                snprintf(token, sizeof(token), "%s", received);
                remember("token", token);
                ui_setup("Mit IPS gekoppelt\nToken erhalten");
            } else if (strcmp(last_detail, "pending") != 0) {
                ui_setup("Verbunden mit Server\nWarte auf IPS:\nClaimCode eintragen und übernehmen");
                strcpy(last_detail, "pending");
            }
            cJSON_Delete(root);
        }
        vTaskDelay(pdMS_TO_TICKS(3000));
    }
}

static int version_of(const char *text)
{
    int major = 0, minor = 0, patch = 0;
    if (text) sscanf(text, "%d.%d.%d", &major, &minor, &patch);
    return major * 10000 + minor * 100 + patch;
}

static int hour_now(void)
{
    int64_t now = adapter_now + (esp_timer_get_time() - adapter_now_at) / 1000000;
    if (now < 0) return -1;
    return (int) ((now % 86400) / 3600);
}

static bool maintenance_open(void)
{
    int hour = hour_now();
    if (hour < 0) return false;
    if (maintenance_from == maintenance_to) return true;
    if (maintenance_from < maintenance_to) return hour >= maintenance_from && hour < maintenance_to;
    return hour >= maintenance_from || hour < maintenance_to;
}

static bool link_ok(void)
{
    return rssi_now() >= -80 && esp_get_free_heap_size() > 80000;
}

static void remember_time(cJSON *root)
{
    cJSON *now = cJSON_GetObjectItem(root, "now");
    if (!now) return;
    int64_t value = (int64_t) now->valuedouble;
    if (value <= 0) return;
    /* Die RTC wird höchstens einmal pro Stunde nachgestellt. */
    static int64_t rtc_written_at;
    adapter_now = value;
    adapter_now_at = esp_timer_get_time();
    homedisplay_ui_set_time(adapter_now);
    if (rtc_written_at == 0 || adapter_now_at - rtc_written_at > 3600000000LL) {
        if (homedisplay_rtc_write(adapter_now) == ESP_OK) rtc_written_at = adapter_now_at;
    }
}

static void copy_string(cJSON *item, char *target, size_t length)
{
    const char *value = cJSON_GetStringValue(item);
    snprintf(target, length, "%s", value ? value : "");
}

static esp_err_t download_to_file(const char *path, const char *target, int timeout_ms, size_t max_bytes)
{
    char url[260];
    snprintf(url, sizeof(url), "%s%s", base_url, path);
    esp_http_client_config_t config;
    configure_http_client(&config, url);
    config.timeout_ms = timeout_ms > 0 ? timeout_ms : 15000;
    esp_http_client_handle_t client = esp_http_client_init(&config);
    if (!client) return ESP_ERR_NO_MEM;
    char header[64];
    snprintf(header, sizeof(header), "Bearer %s", token);
    esp_http_client_set_header(client, "Authorization", header);
    esp_task_wdt_reset();
    esp_err_t error = esp_http_client_open(client, 0);
    if (error != ESP_OK) {
        ESP_LOGW(TAG, "Download-Open %s: %s", path, esp_err_to_name(error));
        esp_http_client_cleanup(client);
        return error;
    }
    esp_http_client_fetch_headers(client);
    int status = esp_http_client_get_status_code(client);
    if (status != 200) {
        char body[200];
        int body_len = esp_http_client_read(client, body, sizeof(body) - 1);
        if (body_len < 0) body_len = 0;
        body[body_len] = '\0';
        ESP_LOGW(TAG, "Download HTTP %d auf %s: %s", status, path, body[0] ? body : "(keine Antwort)");
        esp_http_client_close(client);
        esp_http_client_cleanup(client);
        return status == 404 ? ESP_ERR_NOT_FOUND : ESP_FAIL;
    }
    char temp[96];
    snprintf(temp, sizeof(temp), "%s.part", target);
    FILE *file = fopen(temp, "wb");
    if (!file) {
        ESP_LOGW(TAG, "Download %s: fopen %s fehlgeschlagen (errno %d)", path, temp, errno);
        esp_http_client_close(client);
        esp_http_client_cleanup(client);
        return ESP_FAIL;
    }
    char buffer[1024];
    size_t total = 0;
    /* timeout_ms ist die Pause ohne neue Bytes. Ein langsamer, aber laufender Strom läuft weiter. */
    int64_t stall_us = (int64_t) config.timeout_ms * 1000;
    int64_t deadline = esp_timer_get_time() + stall_us;
    int64_t overall = esp_timer_get_time() + 60000000LL;
    while (true) {
        esp_task_wdt_reset();
        int64_t now = esp_timer_get_time();
        if (now > overall || now > deadline) {
            ESP_LOGW(TAG, "Download-Timeout %s nach %u Byte", path, (unsigned) total);
            error = ESP_ERR_TIMEOUT;
            break;
        }
        int read = esp_http_client_read(client, buffer, sizeof(buffer));
        if (read < 0) {
            ESP_LOGW(TAG, "Download-Lesefehler %s nach %u Byte (Fehler %d)", path, (unsigned) total, read);
            error = ESP_FAIL;
            break;
        }
        if (read == 0) {
            int64_t length = esp_http_client_get_content_length(client);
            if (length > 0 && (int64_t) total < length) {
                ESP_LOGW(TAG, "Download unvollständig %s (%u von %u Byte)", path, (unsigned) total, (unsigned) length);
                error = ESP_FAIL;
            }
            break;
        }
        deadline = esp_timer_get_time() + stall_us;
        total += (size_t) read;
        if (max_bytes > 0 && total > max_bytes) {
            ESP_LOGW(TAG, "Download zu groß %s (%u Byte)", path, (unsigned) total);
            error = ESP_ERR_INVALID_SIZE;
            break;
        }
        if (fwrite(buffer, 1, read, file) != (size_t) read) {
            ESP_LOGW(TAG, "Download %s: Schreibfehler nach %u Byte (errno %d)", path, (unsigned) total, errno);
            error = ESP_FAIL;
            break;
        }
    }
    fclose(file);
    esp_http_client_close(client);
    esp_http_client_cleanup(client);
    if (error == ESP_OK) {
        remove(target);
        if (rename(temp, target) != 0) {
            ESP_LOGW(TAG, "Download %s: rename nach %s fehlgeschlagen (errno %d)", path, target, errno);
            error = ESP_FAIL;
        }
    } else {
        remove(temp);
    }
    return error;
}

/* Katalogbilder, die nicht geladen werden konnten: beim nächsten Manifest erneut versuchen. */
static int images_missing;
static int image_retry_round;
static bool image_retrying;

static void fetch_one_image(const char *id, const char *file, const char *tile_id)
{
    if (!id || !id[0] || !file || !file[0]) return;
    char target[96];
    snprintf(target, sizeof(target), "/storage/%s", file);
    struct stat info;
    if (stat(target, &info) == 0 && info.st_size > 0) return;
    char path[64];
    snprintf(path, sizeof(path), "/v1/images/%s", id);
    homedisplay_ui_status("Lade Bilder");
    esp_err_t error = download_to_file(path, target, 15000, 2 * 1024 * 1024);
    if (error != ESP_OK) {
        if (error == ESP_ERR_NOT_FOUND && image_retry_round >= 1) {
            ESP_LOGW(TAG, "Bild %s fehlt auf dem Server, kein weiterer Versuch", id);
            return;
        }
        ESP_LOGW(TAG, "Bild %s konnte nicht geladen werden (%s), neuer Versuch beim nächsten Manifest", id, esp_err_to_name(error));
        images_missing++;
        return;
    }
    ESP_LOGI(TAG, "Bild %s geladen als %s", id, file);
    if (image_retrying && tile_id && tile_id[0]) homedisplay_ui_refresh_image(tile_id, file);
}

static bool layout_uses_file(cJSON *layout_root, const char *name)
{
    static const char *tile_keys[] = { "imageFile", "mediaFile", "cameraFile" };
    cJSON *page = NULL;
    cJSON_ArrayForEach(page, cJSON_GetObjectItem(layout_root, "pages")) {
        cJSON *tile = NULL;
        cJSON_ArrayForEach(tile, cJSON_GetObjectItem(page, "tiles")) {
            for (size_t key = 0; key < sizeof(tile_keys) / sizeof(tile_keys[0]); key++) {
                const char *value = cJSON_GetStringValue(cJSON_GetObjectItem(tile, tile_keys[key]));
                if (value && strcmp(value, name) == 0) return true;
            }
        }
    }
    return false;
}

/* Der Speicher fasst nur 1 MB. Dateien früherer Layouts (alte Bilder, Hintergründe) machen sonst Platz
 * für neue Bilder unmöglich (errno 28). Behalten wird nur, was das aktuelle Layout nennt, plus die Zwischenspeicher. */
static void prune_storage(cJSON *layout_root)
{
    DIR *dir = opendir("/storage");
    if (!dir) return;
    struct dirent *entry;
    int removed = 0;
    while ((entry = readdir(dir)) != NULL) {
        const char *name = entry->d_name;
        if (strcmp(name, "layout.json") == 0 || strcmp(name, "config.json") == 0 || strcmp(name, "state.json") == 0) continue;
        if (layout_uses_file(layout_root, name)) continue;
        char path[300];
        snprintf(path, sizeof(path), "/storage/%s", name);
        if (remove(path) == 0) removed++;
    }
    closedir(dir);
    size_t total = 0, used = 0;
    if (esp_spiffs_info("storage", &total, &used) == ESP_OK) {
        ESP_LOGI(TAG, "Speicher: %d unbenutzte Dateien entfernt, %u von %u KB belegt", removed, (unsigned) (used / 1024), (unsigned) (total / 1024));
    }
}

/* Lädt Kachelbilder in den Flash, bevor die Ansicht gezeichnet wird. */
static void fetch_images(const char *layout_json)
{
    cJSON *root = cJSON_Parse(layout_json);
    if (!root) return;
    prune_storage(root);
    images_missing = 0;
    cJSON *page = NULL;
    cJSON_ArrayForEach(page, cJSON_GetObjectItem(root, "pages")) {
        cJSON *tile = NULL;
        cJSON_ArrayForEach(tile, cJSON_GetObjectItem(page, "tiles")) {
            const char *kind = cJSON_GetStringValue(cJSON_GetObjectItem(tile, "kind"));
            if (!kind || strcmp(kind, "image") != 0) continue;
            fetch_one_image(
                cJSON_GetStringValue(cJSON_GetObjectItem(tile, "imageId")),
                cJSON_GetStringValue(cJSON_GetObjectItem(tile, "imageFile")),
                cJSON_GetStringValue(cJSON_GetObjectItem(tile, "tileId")));
        }
    }
    cJSON_Delete(root);
}

/* Holt fehlende Katalogbilder aus dem zwischengespeicherten Layout nach, ohne die Ansicht neu zu zeichnen. */
static void retry_missing_images(char *response, size_t length)
{
    if (images_missing <= 0) return;
    if (!read_cache(LAYOUT_CACHE, response, length)) return;
    image_retry_round++;
    image_retrying = true;
    fetch_images(response);
    image_retrying = false;
}

#define CAM_STAMP_MAX 16
typedef struct {
    char id[40];
    int stamp;
} cam_stamp_entry_t;
static cam_stamp_entry_t cam_stamps[CAM_STAMP_MAX];

static bool cam_stamp_unchanged(const char *tile_id, int stamp)
{
    for (int index = 0; index < CAM_STAMP_MAX; index++) {
        if (cam_stamps[index].id[0] && strcmp(cam_stamps[index].id, tile_id) == 0) {
            if (cam_stamps[index].stamp == stamp) return true;
            cam_stamps[index].stamp = stamp;
            return false;
        }
    }
    for (int index = 0; index < CAM_STAMP_MAX; index++) {
        if (!cam_stamps[index].id[0]) {
            snprintf(cam_stamps[index].id, sizeof(cam_stamps[index].id), "%s", tile_id);
            cam_stamps[index].stamp = stamp;
            return false;
        }
    }
    return false;
}

static const char *camera_file_for_tile(cJSON *layout_root, const char *tile_id)
{
    cJSON *page = NULL;
    cJSON_ArrayForEach(page, cJSON_GetObjectItem(layout_root, "pages")) {
        cJSON *tile = NULL;
        cJSON_ArrayForEach(tile, cJSON_GetObjectItem(page, "tiles")) {
            const char *kind = cJSON_GetStringValue(cJSON_GetObjectItem(tile, "kind"));
            const char *id = cJSON_GetStringValue(cJSON_GetObjectItem(tile, "tileId"));
            if (kind && strcmp(kind, "camera") == 0 && id && tile_id && strcmp(id, tile_id) == 0) {
                return cJSON_GetStringValue(cJSON_GetObjectItem(tile, "cameraFile"));
            }
        }
    }
    return NULL;
}

static bool layout_tile_is_live(cJSON *layout, const char *tile_id)
{
    if (!layout || !tile_id) return camera_live;
    cJSON *page = NULL;
    cJSON_ArrayForEach(page, cJSON_GetObjectItem(layout, "pages")) {
        cJSON *tile = NULL;
        cJSON_ArrayForEach(tile, cJSON_GetObjectItem(page, "tiles")) {
            const char *id = cJSON_GetStringValue(cJSON_GetObjectItem(tile, "tileId"));
            if (!id || strcmp(id, tile_id) != 0) continue;
            const char *pace = cJSON_GetStringValue(cJSON_GetObjectItem(tile, "cameraPace"));
            if (pace && strcmp(pace, "interval") == 0) return false;
            if (pace && strcmp(pace, "live") == 0) return true;
            return camera_live;
        }
    }
    return false;
}

/* Kamerabilder gehen ohne Flash direkt in den Speicher und werden dort dekodiert. */
#define CAMERA_BUFFER_SIZE (640 * 1024)
/* Zwei Empfangspuffer: Während ein Bild dekodiert wird, lädt der Client schon das nächste. */
static uint8_t *camera_rx[2];
static int camera_rx_next;
static uint8_t *camera_buffer;
static esp_http_client_handle_t camera_client;

typedef struct {
    char tile_id[40];
    const uint8_t *data;
    size_t length;
} camera_job_t;
static QueueHandle_t camera_jobs;
static SemaphoreHandle_t camera_idle;
static char camera_last_tile[40];
static uint32_t camera_last_crc;

static void camera_decode_task(void *argument)
{
    (void) argument;
    camera_job_t job;
    while (true) {
        if (xQueueReceive(camera_jobs, &job, portMAX_DELAY) != pdTRUE) continue;
        homedisplay_ui_show_camera_jpeg(job.tile_id, job.data, job.length);
        xSemaphoreGive(camera_idle);
    }
}

static bool camera_pipeline_failed;

static bool camera_pipeline_ready(void)
{
    if (camera_jobs) return true;
    if (camera_pipeline_failed) return false;
    for (int side = 0; side < 2; side++) {
        if (!camera_rx[side]) camera_rx[side] = heap_caps_malloc(CAMERA_BUFFER_SIZE, MALLOC_CAP_SPIRAM | MALLOC_CAP_8BIT);
        if (!camera_rx[side]) {
            ESP_LOGW(TAG, "Kamera: kein PSRAM für die Empfangspuffer (frei %u, größter Block %u Byte)",
                     (unsigned) heap_caps_get_free_size(MALLOC_CAP_SPIRAM),
                     (unsigned) heap_caps_get_largest_free_block(MALLOC_CAP_SPIRAM));
            camera_pipeline_failed = true;
            return false;
        }
    }
    if (!camera_idle) camera_idle = xSemaphoreCreateBinary();
    QueueHandle_t jobs = xQueueCreate(1, sizeof(camera_job_t));
    if (!camera_idle || !jobs) {
        if (jobs) vQueueDelete(jobs);
        camera_pipeline_failed = true;
        return false;
    }
    xSemaphoreGive(camera_idle);
    camera_jobs = jobs;
    /* Der Server rechnet mit PHP crc32(); der Prüfwert muss cbf43926 sein. */
    ESP_LOGI(TAG, "Kamera: CRC-Prüfwert %08lx", (unsigned long) esp_rom_crc32_le(0, (const uint8_t *) "123456789", 9));
    /* Unter dem Client-Task, damit Netz und Tipps Vorrang haben. Der Stapel darf im PSRAM liegen. */
    BaseType_t ok = xTaskCreate(camera_decode_task, "camdecode", 6144, NULL, 3, NULL);
    if (ok != pdPASS) ok = xTaskCreateWithCaps(camera_decode_task, "camdecode", 6144, NULL, 3, NULL, MALLOC_CAP_SPIRAM | MALLOC_CAP_8BIT);
    if (ok != pdPASS) {
        ESP_LOGW(TAG, "Kamera: Decoder-Task nicht gestartet (intern frei %u Byte)", (unsigned) heap_caps_get_free_size(MALLOC_CAP_INTERNAL));
        camera_jobs = NULL;
        vQueueDelete(jobs);
        camera_pipeline_failed = true;
        return false;
    }
    return true;
}
static char camera_client_base[160];

static void camera_client_reset(void)
{
    if (!camera_client) return;
    esp_http_client_close(camera_client);
    esp_http_client_cleanup(camera_client);
    camera_client = NULL;
}

/* Lädt ein Bild in camera_buffer. Die Verbindung bleibt für das nächste Bild offen. */
static esp_err_t camera_download(const char *path, const char *shown_crc, size_t *out_length)
{
    *out_length = 0;
    char url[260];
    snprintf(url, sizeof(url), "%s%s", base_url, path);
    if (camera_client && strcmp(camera_client_base, base_url) != 0) camera_client_reset();
    if (!camera_client) {
        esp_http_client_config_t config;
        configure_http_client(&config, url);
        /* Der Server holt das Bild erst bei der Kamera ab; die Kopfzeilen kommen entsprechend spät. */
        config.timeout_ms = 20000;
        config.keep_alive_enable = true;
        camera_client = esp_http_client_init(&config);
        if (!camera_client) return ESP_ERR_NO_MEM;
        char header[64];
        snprintf(header, sizeof(header), "Bearer %s", token);
        esp_http_client_set_header(camera_client, "Authorization", header);
        snprintf(camera_client_base, sizeof(camera_client_base), "%s", base_url);
    } else {
        esp_http_client_set_url(camera_client, url);
    }
    /* Der Server liefert dann nicht noch einmal dasselbe Bild, sondern holt ein neues. */
    if (shown_crc && shown_crc[0]) esp_http_client_set_header(camera_client, "X-HomeDisplay-Frame", shown_crc);
    else esp_http_client_delete_header(camera_client, "X-HomeDisplay-Frame");
    esp_task_wdt_reset();
    esp_err_t error = esp_http_client_open(camera_client, 0);
    if (error != ESP_OK) return error;
    esp_http_client_fetch_headers(camera_client);
    int status = esp_http_client_get_status_code(camera_client);
    if (status != 200) {
        /* -1: Die offene Verbindung war schon zu; der Aufrufer verbindet neu. */
        if (status > 0) ESP_LOGW(TAG, "Kamera HTTP %d auf %s", status, path);
        return ESP_FAIL;
    }
    size_t total = 0;
    int64_t started = esp_timer_get_time();
    int64_t deadline = started + 10000000LL;
    while (!esp_http_client_is_complete_data_received(camera_client)) {
        esp_task_wdt_reset();
        int64_t now = esp_timer_get_time();
        if (now > deadline || now > started + 30000000LL) {
            ESP_LOGW(TAG, "Kamera-Timeout %s nach %u Byte", path, (unsigned) total);
            return ESP_ERR_TIMEOUT;
        }
        /* Ein Tipp wartet nicht auf den Rest des Bildes. */
        if (actions && uxQueueMessagesWaiting(actions) > 0) return ESP_ERR_INVALID_STATE;
        if (total >= CAMERA_BUFFER_SIZE) {
            ESP_LOGW(TAG, "Kamera-Bild zu groß (%u Byte)", (unsigned) total);
            return ESP_ERR_INVALID_SIZE;
        }
        size_t room = CAMERA_BUFFER_SIZE - total;
        int read = esp_http_client_read(camera_client, (char *) camera_buffer + total, room > 8192 ? 8192 : (int) room);
        if (read < 0) return ESP_FAIL;
        if (read == 0) {
            if (esp_http_client_is_complete_data_received(camera_client)) break;
            int64_t length = esp_http_client_get_content_length(camera_client);
            if (length > 0 && (int64_t) total < length) return ESP_FAIL;
            break;
        }
        total += (size_t) read;
        deadline = esp_timer_get_time() + 10000000LL;
    }
    if (total < 4) return ESP_FAIL;
    *out_length = total;
    return ESP_OK;
}

/* Liefert false nur, wenn der Server dasselbe Bild noch einmal geschickt hat. */
static bool fetch_one_camera(const char *tile_id, const char *file, bool quiet)
{
    if (!tile_id || !tile_id[0] || !file || !file[0]) return true;
    bool has_frame = false;
    if (!homedisplay_ui_camera_wanted(tile_id, &has_frame)) return true;
    if (!camera_pipeline_ready()) {
        ESP_LOGW(TAG, "Kamera: kein Speicher für die Empfangspuffer");
        return true;
    }
    camera_buffer = camera_rx[camera_rx_next];
    if (!quiet && !has_frame) {
        char status[96];
        snprintf(status, sizeof(status), "Lade Kamera\n%s", tile_id);
        homedisplay_ui_status(status);
    }
    char path[80];
    snprintf(path, sizeof(path), "/v1/camera/%s", tile_id);
    char shown_crc[12] = "";
    if (has_frame && strcmp(camera_last_tile, tile_id) == 0) snprintf(shown_crc, sizeof(shown_crc), "%08lx", (unsigned long) camera_last_crc);
    int64_t started = esp_timer_get_time();
    bool reused = camera_client != NULL;
    size_t length = 0;
    esp_err_t error = camera_download(path, shown_crc, &length);
    if (error == ESP_ERR_INVALID_STATE) {
        camera_client_reset();
        return true;
    }
    if (error != ESP_OK && reused) {
        /* Der Server hat die offene Verbindung geschlossen: einmal frisch verbinden. */
        camera_client_reset();
        error = camera_download(path, shown_crc, &length);
    }
    if (error != ESP_OK) {
        camera_client_reset();
        ESP_LOGW(TAG, "Kamera %s konnte nicht geladen werden (%s)", tile_id, esp_err_to_name(error));
        return true;
    }
    int load_ms = (int) ((esp_timer_get_time() - started) / 1000);
    uint32_t crc = esp_rom_crc32_le(0, camera_buffer, length);
    bool same = has_frame && crc == camera_last_crc && strcmp(camera_last_tile, tile_id) == 0;
    ESP_LOGI(TAG, "Kamera geladen %s: %u Byte in %d ms%s%s", tile_id, (unsigned) length, load_ms,
             reused ? " (offene Verbindung)" : "", same ? ", unverändert" : "");
    if (same) return false;
    /* Wartet nur, bis das vorige Bild dekodiert ist; dieser Puffer ist dann frei. */
    if (xSemaphoreTake(camera_idle, pdMS_TO_TICKS(3000)) != pdTRUE) return true;
    camera_job_t job;
    snprintf(job.tile_id, sizeof(job.tile_id), "%s", tile_id);
    job.data = camera_buffer;
    job.length = length;
    if (xQueueSend(camera_jobs, &job, 0) != pdTRUE) {
        xSemaphoreGive(camera_idle);
        return true;
    }
    camera_last_crc = crc;
    snprintf(camera_last_tile, sizeof(camera_last_tile), "%s", tile_id);
    camera_rx_next ^= 1;
    return true;
}

static cJSON *read_layout_cache(void)
{
    FILE *layout_file = fopen(LAYOUT_CACHE, "r");
    if (!layout_file) return NULL;
    fseek(layout_file, 0, SEEK_END);
    long size = ftell(layout_file);
    /* Gleiche Grenze wie der Antwortpuffer: größere Layouts mit vielen Seiten ließen Kamera und Medien sonst stumm ausfallen. */
    if (size <= 0 || size > 49152) {
        static bool warned;
        if (!warned) {
            ESP_LOGW(TAG, "Layout-Zwischenspeicher nicht lesbar (%ld Byte)", size);
            warned = true;
        }
        fclose(layout_file);
        return NULL;
    }
    fseek(layout_file, 0, SEEK_SET);
    char *layout_text = heap_caps_malloc((size_t) size + 1, MALLOC_CAP_SPIRAM | MALLOC_CAP_8BIT);
    if (!layout_text) layout_text = malloc((size_t) size + 1);
    if (!layout_text) {
        fclose(layout_file);
        return NULL;
    }
    if (fread(layout_text, 1, (size_t) size, layout_file) != (size_t) size) {
        free(layout_text);
        fclose(layout_file);
        return NULL;
    }
    layout_text[size] = '\0';
    fclose(layout_file);
    cJSON *layout = cJSON_Parse(layout_text);
    free(layout_text);
    return layout;
}

static void fetch_layout_cameras(const char *layout_json)
{
    if (!homedisplay_ui_page_visible()) return;
    cJSON *root = cJSON_Parse(layout_json);
    if (!root) return;
    cJSON *page = NULL;
    cJSON_ArrayForEach(page, cJSON_GetObjectItem(root, "pages")) {
        cJSON *tile = NULL;
        cJSON_ArrayForEach(tile, cJSON_GetObjectItem(page, "tiles")) {
            const char *kind = cJSON_GetStringValue(cJSON_GetObjectItem(tile, "kind"));
            if (!kind || strcmp(kind, "camera") != 0) continue;
            fetch_one_camera(
                cJSON_GetStringValue(cJSON_GetObjectItem(tile, "tileId")),
                cJSON_GetStringValue(cJSON_GetObjectItem(tile, "cameraFile")),
                false);
        }
    }
    cJSON_Delete(root);
}

static void sync_cameras_from_state(const char *state_json)
{
    if (!homedisplay_ui_page_visible()) return;
    cJSON *state = cJSON_Parse(state_json);
    if (!state) return;
    if (cJSON_IsTrue(cJSON_GetObjectItem(state, "unchanged"))) {
        cJSON_Delete(state);
        return;
    }
    cJSON *layout = read_layout_cache();
    cJSON *tile = NULL;
    cJSON_ArrayForEach(tile, cJSON_GetObjectItem(state, "tiles")) {
        cJSON *stamp_item = cJSON_GetObjectItem(tile, "cameraSeq");
        if (!stamp_item || !cJSON_IsNumber(stamp_item)) continue;
        const char *tile_id = cJSON_GetStringValue(cJSON_GetObjectItem(tile, "tileId"));
        int stamp = stamp_item->valueint;
        if (!tile_id || stamp <= 0) continue;
        if (layout && layout_tile_is_live(layout, tile_id)) continue;
        /* Nur Kacheln der gezeigten Seite. Der Stempel bleibt sonst offen, damit der Seitenwechsel nachlädt. */
        bool has_frame = false;
        if (!homedisplay_ui_camera_wanted(tile_id, &has_frame)) continue;
        if (cam_stamp_unchanged(tile_id, stamp) && has_frame) continue;
        const char *file = layout ? camera_file_for_tile(layout, tile_id) : NULL;
        if (file) fetch_one_camera(tile_id, file, false);
    }
    if (layout) cJSON_Delete(layout);
    cJSON_Delete(state);
}

static int64_t next_live_scan_us;

static int tile_live_fps(cJSON *tile)
{
    cJSON *item = cJSON_GetObjectItem(tile, "cameraLiveFps");
    int fps = (item && cJSON_IsNumber(item)) ? item->valueint : camera_live_fps;
    if (fps < 1) fps = camera_live_fps > 0 ? camera_live_fps : 3;
    if (fps > 5) fps = 5;
    return fps;
}

static struct {
    char id[40];
    int64_t next_us;
} live_slots[CAM_STAMP_MAX];

/* Gleiches Bild erhalten: bald erneut fragen statt eine ganze Periode zu warten. */
static void live_tile_retry(const char *tile_id, int delay_ms)
{
    for (int index = 0; index < CAM_STAMP_MAX; index++) {
        if (live_slots[index].id[0] && strcmp(live_slots[index].id, tile_id) == 0) {
            live_slots[index].next_us = esp_timer_get_time() + (int64_t) delay_ms * 1000;
            return;
        }
    }
}

static bool live_tile_due(const char *tile_id, int fps)
{
    int64_t now = esp_timer_get_time();
    int64_t period = 1000000 / (fps > 0 ? fps : 1);
    for (int index = 0; index < CAM_STAMP_MAX; index++) {
        if (live_slots[index].id[0] && strcmp(live_slots[index].id, tile_id) == 0) {
            if (now < live_slots[index].next_us) return false;
            live_slots[index].next_us = now + period;
            return true;
        }
    }
    for (int index = 0; index < CAM_STAMP_MAX; index++) {
        if (!live_slots[index].id[0]) {
            snprintf(live_slots[index].id, sizeof(live_slots[index].id), "%s", tile_id);
            live_slots[index].next_us = now + period;
            return true;
        }
    }
    return true;
}

static void fetch_live_cameras(void)
{
    if (!homedisplay_ui_page_visible()) return;
    int64_t now = esp_timer_get_time();
    if (now < next_live_scan_us) return;
    cJSON *layout = read_layout_cache();
    if (!layout) {
        next_live_scan_us = now + 1000000;
        return;
    }
    int soonest_ms = 500;
    bool any = false;
    cJSON *page = NULL;
    cJSON_ArrayForEach(page, cJSON_GetObjectItem(layout, "pages")) {
        cJSON *tile = NULL;
        cJSON_ArrayForEach(tile, cJSON_GetObjectItem(page, "tiles")) {
            const char *kind = cJSON_GetStringValue(cJSON_GetObjectItem(tile, "kind"));
            if (!kind || strcmp(kind, "camera") != 0) continue;
            const char *id = cJSON_GetStringValue(cJSON_GetObjectItem(tile, "tileId"));
            if (!id) continue;
            if (!layout_tile_is_live(layout, id)) {
                /* Nach einem Seitenwechsel ohne Bild: sofort laden, höchstens einmal je Sekunde. */
                bool has_frame = false;
                if (homedisplay_ui_camera_wanted(id, &has_frame) && !has_frame && live_tile_due(id, 1)) {
                    fetch_one_camera(id, cJSON_GetStringValue(cJSON_GetObjectItem(tile, "cameraFile")), true);
                }
                continue;
            }
            int fps = tile_live_fps(tile);
            any = true;
            int period_ms = 1000 / fps;
            if (period_ms < soonest_ms) soonest_ms = period_ms;
            if (!live_tile_due(id, fps)) continue;
            if (!fetch_one_camera(id, cJSON_GetStringValue(cJSON_GetObjectItem(tile, "cameraFile")), true)) {
                live_tile_retry(id, 250);
            }
        }
    }
    cJSON_Delete(layout);
    if (!any) soonest_ms = 500;
    if (soonest_ms < 200) soonest_ms = 200;
    next_live_scan_us = now + (int64_t) soonest_ms * 1000;
}

static cam_stamp_entry_t media_stamps[CAM_STAMP_MAX];

static bool media_stamp_unchanged(const char *tile_id, int stamp)
{
    for (int index = 0; index < CAM_STAMP_MAX; index++) {
        if (media_stamps[index].id[0] && strcmp(media_stamps[index].id, tile_id) == 0) {
            if (media_stamps[index].stamp == stamp) return true;
            media_stamps[index].stamp = stamp;
            return false;
        }
    }
    for (int index = 0; index < CAM_STAMP_MAX; index++) {
        if (!media_stamps[index].id[0]) {
            snprintf(media_stamps[index].id, sizeof(media_stamps[index].id), "%s", tile_id);
            media_stamps[index].stamp = stamp;
            return false;
        }
    }
    return false;
}

static const char *media_file_for_tile(cJSON *layout_root, const char *tile_id)
{
    cJSON *page = NULL;
    cJSON_ArrayForEach(page, cJSON_GetObjectItem(layout_root, "pages")) {
        cJSON *tile = NULL;
        cJSON_ArrayForEach(tile, cJSON_GetObjectItem(page, "tiles")) {
            const char *kind = cJSON_GetStringValue(cJSON_GetObjectItem(tile, "kind"));
            const char *id = cJSON_GetStringValue(cJSON_GetObjectItem(tile, "tileId"));
            const char *source = cJSON_GetStringValue(cJSON_GetObjectItem(tile, "imageSource"));
            if (kind && strcmp(kind, "image") == 0 && source && strcmp(source, "media") == 0 && id && tile_id && strcmp(id, tile_id) == 0) {
                return cJSON_GetStringValue(cJSON_GetObjectItem(tile, "mediaFile"));
            }
        }
    }
    return NULL;
}

static void fetch_one_media(const char *tile_id, const char *file)
{
    if (!tile_id || !tile_id[0] || !file || !file[0]) return;
    char target[96];
    snprintf(target, sizeof(target), "/storage/%s", file);
    char path[80];
    snprintf(path, sizeof(path), "/v1/media/%s", tile_id);
    homedisplay_ui_status("Lade Medien");
    if (download_to_file(path, target, 10000, 2 * 1024 * 1024) != ESP_OK) {
        ESP_LOGW(TAG, "Medien %s konnte nicht geladen werden", tile_id);
        return;
    }
    homedisplay_ui_refresh_image(tile_id, file);
}

static void fetch_layout_media(const char *layout_json)
{
    cJSON *root = cJSON_Parse(layout_json);
    if (!root) return;
    cJSON *page = NULL;
    cJSON_ArrayForEach(page, cJSON_GetObjectItem(root, "pages")) {
        cJSON *tile = NULL;
        cJSON_ArrayForEach(tile, cJSON_GetObjectItem(page, "tiles")) {
            const char *kind = cJSON_GetStringValue(cJSON_GetObjectItem(tile, "kind"));
            const char *source = cJSON_GetStringValue(cJSON_GetObjectItem(tile, "imageSource"));
            if (!kind || strcmp(kind, "image") != 0 || !source || strcmp(source, "media") != 0) continue;
            fetch_one_media(
                cJSON_GetStringValue(cJSON_GetObjectItem(tile, "tileId")),
                cJSON_GetStringValue(cJSON_GetObjectItem(tile, "mediaFile")));
        }
    }
    cJSON_Delete(root);
}

static void sync_media_from_state(const char *state_json)
{
    cJSON *state = cJSON_Parse(state_json);
    if (!state) return;
    if (cJSON_IsTrue(cJSON_GetObjectItem(state, "unchanged"))) {
        cJSON_Delete(state);
        return;
    }
    cJSON *layout = read_layout_cache();
    cJSON *tile = NULL;
    cJSON_ArrayForEach(tile, cJSON_GetObjectItem(state, "tiles")) {
        cJSON *stamp_item = cJSON_GetObjectItem(tile, "mediaSeq");
        if (!stamp_item || !cJSON_IsNumber(stamp_item)) continue;
        const char *tile_id = cJSON_GetStringValue(cJSON_GetObjectItem(tile, "tileId"));
        int stamp = stamp_item->valueint;
        if (!tile_id || stamp <= 0) continue;
        if (media_stamp_unchanged(tile_id, stamp)) continue;
        const char *file = layout ? media_file_for_tile(layout, tile_id) : NULL;
        if (file) fetch_one_media(tile_id, file);
    }
    if (layout) cJSON_Delete(layout);
    cJSON_Delete(state);
}

static void apply_config_document(const char *json)
{
    homedisplay_ui_apply_config(json);
    cJSON *document = cJSON_Parse(json);
    if (!document) return;
    cJSON *item = cJSON_GetObjectItem(document, "stateIntervalSec");
    if (item) state_interval = item->valueint;
    item = cJSON_GetObjectItem(document, "idleStateIntervalSec");
    if (item) idle_interval = item->valueint;
    item = cJSON_GetObjectItem(document, "cameraLiveFps");
    if (item && item->valueint > 0) camera_live_fps = item->valueint;
    item = cJSON_GetObjectItem(document, "cameraLive");
    if (item) camera_live = cJSON_IsTrue(item);
    item = cJSON_GetObjectItem(document, "manifestIntervalSec");
    if (item && item->valueint >= 15) manifest_interval_sec = item->valueint;
    item = cJSON_GetObjectItem(document, "maintenanceFrom");
    if (item) maintenance_from = item->valueint;
    item = cJSON_GetObjectItem(document, "maintenanceTo");
    if (item) maintenance_to = item->valueint;
    item = cJSON_GetObjectItem(document, "firmwareCheckMinutes");
    if (item && item->valueint >= 5 && item->valueint <= 1440) firmware_check_minutes = item->valueint;
    cJSON_Delete(document);
}

/* Zuletzt bekannte Ansicht, Einstellungen und Werte aus dem Flash, damit das Panel ohne Adapter nicht leer bleibt. */
static void restore_cache(char *buffer, size_t length)
{
    if (read_cache(CONFIG_CACHE, buffer, length)) {
        apply_config_document(buffer);
        recall("config_sha", config_sha, sizeof(config_sha));
    }
    if (read_cache(LAYOUT_CACHE, buffer, length)) {
        homedisplay_ui_apply_layout(buffer);
        recall("layout_sha", layout_sha, sizeof(layout_sha));
        if (read_cache(STATE_CACHE, buffer, length)) {
            homedisplay_ui_apply_state(buffer);
        }
        homedisplay_ui_status("Zwischengespeicherte Ansicht");
    }
}

/* Befehle aus dem Manifest: restart, testPattern, resync, update. Jeder Befehl wird nur einmal ausgeführt. */
static void run_command(cJSON *root)
{
    cJSON *command = cJSON_GetObjectItem(root, "command");
    const char *name = cJSON_GetStringValue(cJSON_GetObjectItem(command, "name"));
    const char *id = cJSON_GetStringValue(cJSON_GetObjectItem(command, "id"));
    if (!name || !id || strcmp(id, last_command) == 0) return;
    snprintf(last_command, sizeof(last_command), "%s", id);
    remember("command", last_command);
    ESP_LOGI(TAG, "Befehl %s", name);
    if (strcmp(name, "restart") == 0) {
        /* Verhindert Neustart-Schleife, wenn der Befehl nach dem Reboot erneut im Manifest hängt. */
        if ((esp_timer_get_time() - started_at) < 120000000LL) {
            ESP_LOGW(TAG, "Restart-Befehl ignoriert (kurz nach Boot)");
            return;
        }
        homedisplay_ui_status("Neustart");
        vTaskDelay(pdMS_TO_TICKS(500));
        esp_restart();
    } else if (strcmp(name, "testPattern") == 0) {
        homedisplay_ui_test_pattern(true);
    } else if (strcmp(name, "testPatternOff") == 0) {
        homedisplay_ui_test_pattern(false);
    } else if (strcmp(name, "resync") == 0) {
        layout_sha[0] = '\0';
        config_sha[0] = '\0';
        last_seq = -1;
    } else if (strcmp(name, "update") == 0) {
        update_requested = true;
    }
}

static void pull_manifest(char *response, size_t length)
{
    if (token[0] == '\0') {
        return;
    }
    esp_task_wdt_reset();
    ui_setup("Verbinde mit Server\nRufe Manifest ab ...");
    if (request("/v1/manifest", "GET", NULL, response, length) != ESP_OK) {
        if (last_http_status == 401) {
            ui_setup("Token ungültig\nClaimCode in IPS prüfen\nNeu koppeln (Serial: k)");
        } else {
            ui_request_error("Manifest fehlgeschlagen", "/v1/manifest");
        }
        return;
    }
    cJSON *root = cJSON_Parse(response);
    if (!root) {
        ui_setup("Manifest ungültig\nServer-Antwort nicht lesbar");
        return;
    }
    remember_time(root);
    run_command(root);
    cJSON *firmware = cJSON_GetObjectItem(root, "firmware");
    cJSON *config = cJSON_GetObjectItem(root, "config");
    cJSON *layout = cJSON_GetObjectItem(root, "layout");
    copy_string(cJSON_GetObjectItem(firmware, "version"), firmware_version, sizeof(firmware_version));
    copy_string(cJSON_GetObjectItem(firmware, "sha256"), firmware_sha, sizeof(firmware_sha));
    copy_string(cJSON_GetObjectItem(firmware, "signature"), firmware_signature, sizeof(firmware_signature));
    char next_config[80];
    char next_layout[80];
    copy_string(cJSON_GetObjectItem(config, "sha256"), next_config, sizeof(next_config));
    copy_string(cJSON_GetObjectItem(layout, "sha256"), next_layout, sizeof(next_layout));
    int layout_version = cJSON_GetObjectItem(layout, "version") ? cJSON_GetObjectItem(layout, "version")->valueint : 0;
    const char *min_firmware = cJSON_GetStringValue(cJSON_GetObjectItem(layout, "minFirmware"));
    layout_held = min_firmware && version_of(HOMEDISPLAY_FIRMWARE_VERSION) < version_of(min_firmware);
    cJSON_Delete(root);
    if (next_config[0] && strcmp(next_config, config_sha) != 0) {
        ui_setup("Server verbunden\nLade Einstellungen ...");
        if (request("/v1/config", "GET", NULL, response, length) == ESP_OK) {
            snprintf(config_sha, sizeof(config_sha), "%s", next_config);
            apply_config_document(response);
            write_cache(CONFIG_CACHE, response);
            remember("config_sha", config_sha);
        }
    }
    if (layout_held) {
        ui_setup("Vorlage wartet\nFirmware zu alt für Layout\nBitte OTA aktualisieren");
        return;
    }
    if (!next_layout[0] || layout_version <= 0) {
        ui_setup("Noch keine Vorlage\nIn IPS: Layout zuweisen\nund veröffentlichen");
        return;
    }
    if (strcmp(next_layout, layout_sha) == 0 && homedisplay_ui_layout_ready()) {
        retry_missing_images(response, length);
        return;
    }
    if (strcmp(next_layout, layout_sha) == 0 && read_cache(LAYOUT_CACHE, response, length)) {
        homedisplay_ui_apply_layout(response);
        /* Neue Kacheln haben noch keine Werte: den vollständigen Stand erneut anfordern. */
        last_seq = -1;
        if (homedisplay_ui_layout_ready()) {
            /* Nach dem Start fehlen evtl. noch Bilder, die zuvor nicht geladen werden konnten. */
            image_retry_round = -1;
            images_missing = 1;
            retry_missing_images(response, length);
            return;
        }
    }
    if (strcmp(next_layout, layout_sha) != 0) {
        ESP_LOGI(TAG, "Layout-Hash gewechselt: %.8s -> %.8s", layout_sha[0] ? layout_sha : "(leer)", next_layout);
    }
    ui_setup("Hole Vorlage vom Server\nLayout wird geladen ...");
    if (request("/v1/layout", "GET", NULL, response, length) != ESP_OK) {
        ui_setup("Vorlage nicht erreichbar\n/v1/layout fehlgeschlagen");
        return;
    }
    ui_setup("Verarbeite Vorlage\nLade Katalogbilder ...");
    esp_task_wdt_reset();
    image_retry_round = 0;
    fetch_images(response);
    esp_task_wdt_reset();
    /* Ansicht zuerst zeigen – Kameras/Medien kommen danach bzw. über /v1/state,
     * damit eine hängende ONVIF-Kamera den Start nicht blockiert. */
    ui_setup("Verarbeite Vorlage\nZeichne Ansicht ...");
    snprintf(layout_sha, sizeof(layout_sha), "%s", next_layout);
    homedisplay_ui_apply_layout(response);
    write_cache(LAYOUT_CACHE, response);
    remember("layout_sha", layout_sha);
    last_seq = -1;
    esp_task_wdt_reset();
    ui_setup("Ansicht geladen\nLade Kameras und Medien ...");
    fetch_layout_cameras(response);
    esp_task_wdt_reset();
    fetch_layout_media(response);
    esp_task_wdt_reset();
}

static void post_action(const char *tile_id, const char *action_id, int value)
{
    if (!actions || !tile_id || !action_id) return;
    action_message_t message = {0};
    snprintf(message.tile, sizeof(message.tile), "%s", tile_id);
    snprintf(message.action, sizeof(message.action), "%s", action_id);
    message.value = value;
    if (xQueueSend(actions, &message, 0) == pdTRUE) return;
    /* Volle Schlange: ältesten Tipp verdrängen, damit der letzte ankommt. */
    action_message_t dropped;
    xQueueReceive(actions, &dropped, 0);
    xQueueSend(actions, &message, 0);
}

static bool send_queued_action(void)
{
    action_message_t message;
    if (!actions || xQueueReceive(actions, &message, 0) != pdTRUE) return false;
    char request_id[20];
    snprintf(request_id, sizeof(request_id), "%08lx%08lx", (unsigned long) esp_random(), (unsigned long) esp_random());
    char body[220];
    snprintf(body, sizeof(body), "{\"tileId\":\"%s\",\"actionId\":\"%s\",\"value\":%d,\"requestId\":\"%s\"}", message.tile, message.action, message.value, request_id);
    char response[256];
    /* Ein Wiederholungsversuch mit derselben requestId; der Adapter entdoppelt. */
    if (request("/v1/actions", "POST", body, response, sizeof(response)) != ESP_OK) {
        vTaskDelay(pdMS_TO_TICKS(500));
        request("/v1/actions", "POST", body, response, sizeof(response));
    }
    return true;
}

static void send_health(char *response, size_t length)
{
    char body[760];
    char light[200];
    homedisplay_ui_light_json(light, sizeof(light));
    int64_t uptime = (esp_timer_get_time() - started_at) / 1000000;
    int64_t data_age = last_success_at ? (esp_timer_get_time() - last_success_at) / 1000000 : -1;
    snprintf(body, sizeof(body),
             "{\"firmware\":\"" HOMEDISPLAY_FIRMWARE_VERSION "\",\"available\":\"%s\",\"progress\":%d,\"updateError\":\"%s\",\"rollback\":\"%s\","
             "\"rssi\":%d,\"heap\":%lu,\"minHeap\":%lu,\"uptime\":%lld,\"resetReason\":%d,\"dataAge\":%lld,\"frames\":%lu,\"failures\":%d,%s}",
             firmware_version, progress, update_error, rollback_reason,
             rssi_now(), (unsigned long) esp_get_free_heap_size(), (unsigned long) esp_get_minimum_free_heap_size(),
             (long long) uptime, (int) esp_reset_reason(), (long long) data_age, (unsigned long) homedisplay_ui_frames(), failures, light);
    request("/v1/health", "POST", body, response, length);
}

/* Nach dem Einschalten sofort aktualisieren, auch außerhalb des Wartungsfensters.
   Zurückgestellte Versuche bleiben in den ersten 30 Minuten sofort, höchstens drei Downloads. */
static bool boot_update_pending(int64_t now)
{
    return update_after_boot && boot_update_attempts < 3 && started_at > 0
        && (now - started_at) < 30 * 60 * 1000000LL;
}

/* Auf neue Programme wird nur alle firmware_check_minutes geprüft. Ist eine neuere Version gefunden, wartet die
   Anzeige auf das Wartungsfenster, ohne erneut zu warten. „update“, ein Neustart und eine zurückgehaltene Ansicht
   gelten sofort: sonst bleibt das Display leer, bis das Fenster aufgeht. */
static void maybe_update(void)
{
    int64_t now = esp_timer_get_time();
    bool boot = boot_update_pending(now);
    bool forced = update_requested || layout_held || boot;
    if (!update_requested && !firmware_newer && now < next_firmware_check) {
        /* Bei Sperre und kurz nach dem Neustart entfällt die Stundenwartezeit. Die zwei Minuten nach einem Fehlversuch bleiben. */
        bool urgent = layout_held || boot;
        if (!urgent || (next_firmware_check - now) <= 2 * 60 * 1000000LL) return;
    }
    if (!forced && !firmware_newer) {
        next_firmware_check = now + (int64_t) firmware_check_minutes * 60 * 1000000LL;
    }
    if (firmware_sha[0] == '\0' || firmware_signature[0] == '\0') {
        update_requested = false;
        firmware_newer = false;
        if (layout_held || boot) next_firmware_check = now + 2 * 60 * 1000000LL;
        return;
    }
    if (version_of(firmware_version) <= version_of(HOMEDISPLAY_FIRMWARE_VERSION)) {
        update_requested = false;
        firmware_newer = false;
        update_error[0] = '\0';
        update_after_boot = false;
        return;
    }
    firmware_newer = true;
    if (!forced && !maintenance_open()) {
        snprintf(update_error, sizeof(update_error), "Wartet auf das Wartungsfenster");
        return;
    }
    if (homedisplay_ui_busy() || !link_ok()) {
        snprintf(update_error, sizeof(update_error), "Aktualisierung zurückgestellt");
        if (layout_held || boot) next_firmware_check = now + 2 * 60 * 1000000LL;
        return;
    }
    homedisplay_ui_lock(true);
    homedisplay_ui_status("Aktualisierung");
    progress = 0;
    char url[220];
    snprintf(url, sizeof(url), "%s/v1/firmware", base_url);
    update_requested = false;
    if (boot) boot_update_attempts++;
    esp_err_t error = homedisplay_ota_run(url, token, firmware_sha, firmware_signature, &progress);
    homedisplay_ui_lock(false);
    if (error != ESP_OK) {
        firmware_newer = false;
        /* Zurückgehaltene Ansicht oder frischer Neustart: nicht erst in einer Stunde, sonst bleibt das Display leer. */
        if (layout_held || boot_update_pending(esp_timer_get_time())) {
            next_firmware_check = esp_timer_get_time() + 2 * 60 * 1000000LL;
        }
        snprintf(update_error, sizeof(update_error), "Aktualisierung fehlgeschlagen");
    }
}

static void confirm_boot(void)
{
    if (!pending_verify) return;
    esp_ota_mark_app_valid_cancel_rollback();
    pending_verify = false;
    rollback_reason[0] = '\0';
    remember("rollback", "");
}

/* Frühere Versionen legten Kamerabilder (-a/-b) im Flash ab. Sie werden nicht mehr gebraucht. */
static void cleanup_camera_files(void)
{
    DIR *dir = opendir("/storage");
    if (!dir) return;
    struct dirent *entry;
    int removed = 0;
    while ((entry = readdir(dir)) != NULL) {
        const char *name = entry->d_name;
        const char *dot = strrchr(name, '.');
        size_t length = strlen(name);
        bool slot_file = dot && dot - name >= 2 && (dot[-2] == '-') && (dot[-1] == 'a' || dot[-1] == 'b');
        bool part_file = length > 5 && strcmp(name + length - 5, ".part") == 0;
        if (!slot_file && !part_file) continue;
        char path[300];
        snprintf(path, sizeof(path), "/storage/%s", name);
        if (remove(path) == 0) removed++;
    }
    closedir(dir);
    if (removed > 0) ESP_LOGI(TAG, "%d alte Kamera-Dateien entfernt", removed);
}

static void client_task(void *argument)
{
    (void) argument;
    ESP_LOGI(TAG, "Client gestartet");
    cleanup_camera_files();
    started_at = esp_timer_get_time();
    esp_task_wdt_add(NULL);
    const esp_partition_t *running = esp_ota_get_running_partition();
    esp_ota_img_states_t image_state;
    if (running && esp_ota_get_state_partition(running, &image_state) == ESP_OK && image_state == ESP_OTA_IMG_PENDING_VERIFY) {
        pending_verify = true;
    }
    recall("rollback", rollback_reason, sizeof(rollback_reason));
    recall("base", base_url, sizeof(base_url));
    recall("token", token, sizeof(token));
    recall("command", last_command, sizeof(last_command));
    if (strlen(CONFIG_HOMEDISPLAY_ADAPTER_URL) > 0 && base_url[0] == '\0') snprintf(base_url, sizeof(base_url), "%s", CONFIG_HOMEDISPLAY_ADAPTER_URL);
    mdns_init();
    homedisplay_ui_set_action(post_action);
    char *response = heap_caps_malloc(49152, MALLOC_CAP_SPIRAM | MALLOC_CAP_8BIT);
    size_t response_length = 49152;
    if (!response) {
        response = malloc(16384);
        response_length = 16384;
    }
    if (!response) {
        homedisplay_ui_status("Zu wenig Speicher");
        esp_task_wdt_delete(NULL);
        vTaskDelete(NULL);
        return;
    }
    /* Config aus Cache; Layout erst nach WLAN und ohne Bild-Decode (sonst grüner Schirm / WDT). */
    if (read_cache(CONFIG_CACHE, response, response_length)) {
        apply_config_document(response);
        recall("config_sha", config_sha, sizeof(config_sha));
    }
    /* Layout-SHA aus NVS behalten – nur echte Manifest-Aenderungen neu zeichnen. */
    recall("layout_sha", layout_sha, sizeof(layout_sha));
    esp_task_wdt_reset();
    ensure_pairing_code();
    homedisplay_ui_set_pairing_code(pairing_code);
    ui_setup("Warte auf WLAN ...\nSSID und Empfang prüfen");
    while (!homedisplay_wifi_connected()) {
        esp_task_wdt_reset();
        homedisplay_serial_poll();
        vTaskDelay(pdMS_TO_TICKS(500));
    }
    ui_setup("WLAN verbunden\nStarte Synchronisation ...");
    if (token[0] == '\0') {
        pair_until_token();
    } else {
        /* OTA-Rollback vermeiden, sobald WLAN + Token stehen – nicht erst nach /v1/state. */
        confirm_boot();
    }
    pull_manifest(response, response_length);
    confirm_boot();
    int64_t next_manifest = esp_timer_get_time();
    int64_t verify_deadline = esp_timer_get_time() + 180000000;
    int64_t test_pattern_until = CONFIG_HOMEDISPLAY_BOOT_TEST_SECONDS > 0 ? esp_timer_get_time() + (int64_t) CONFIG_HOMEDISPLAY_BOOT_TEST_SECONDS * 1000000 : 0;
    while (true) {
        homedisplay_serial_poll();
        esp_task_wdt_reset();
        if (test_pattern_until && esp_timer_get_time() > test_pattern_until) {
            homedisplay_ui_test_pattern(false);
            test_pattern_until = 0;
        }
        if (token[0] == '\0') pair_until_token();
        int64_t now = esp_timer_get_time();
        if (!homedisplay_wifi_connected()) {
            set_online(false);
            ui_setup("WLAN getrennt\nVerbindung wird wiederhergestellt ...");
            vTaskDelay(pdMS_TO_TICKS(2000));
            continue;
        }
        if (base_url[0] == '\0') {
            ui_setup("WLAN verbunden\nSuche Dienst (mDNS) ...");
            discover();
            if (base_url[0] == '\0') {
                vTaskDelay(pdMS_TO_TICKS(2000));
                continue;
            }
        }
        if (now >= next_manifest) {
            pull_manifest(response, response_length);
            int jitter = esp_random() % 15;
            int interval = manifest_interval_sec > 10 ? manifest_interval_sec : 60;
            next_manifest = now + (int64_t) (interval + jitter) * 1000000;
            maybe_update();
        }
        send_queued_action();
        char path[64];
        snprintf(path, sizeof(path), "/v1/state?since=%d&visible=%d", last_seq, homedisplay_ui_page_visible() ? 1 : 0);
        esp_err_t error = request(path, "GET", NULL, response, response_length);
        cJSON *root = NULL;
        if (error == ESP_OK) {
            root = cJSON_Parse(response);
            if (!root) {
                /* Leere oder kaputte Antwort ist kein Erfolg: sonst bleiben Werte und Diagramme still leer. */
                ESP_LOGW(TAG, "State-Antwort nicht lesbar (%u Byte): %.80s", (unsigned) strlen(response), response);
                error = ESP_FAIL;
            }
        }
        if (error == ESP_OK) {
            failures = 0;
            cJSON *seq = cJSON_GetObjectItem(root, "seq");
            bool unchanged = cJSON_IsTrue(cJSON_GetObjectItem(root, "unchanged"));
            if (seq) last_seq = seq->valueint;
            remember_time(root);
            cJSON_Delete(root);
            sync_cameras_from_state(response);
            sync_media_from_state(response);
            /* Vor dem Zeichnen online setzen, sonst fällt ein Update in die ausgeblendete Seite. */
            set_online(true);
            homedisplay_ui_apply_state(response);
            if (!unchanged && (state_cache_at == 0 || esp_timer_get_time() - state_cache_at > 300000000LL)) {
                if (write_cache(STATE_CACHE, response)) state_cache_at = esp_timer_get_time();
            }
            confirm_boot();
            homedisplay_ui_status(layout_held ? "Ansicht wartet auf ein neueres Programm" : "Hausanzeige verbunden");
        } else if (error != ESP_ERR_WIFI_NOT_CONNECT) {
            failures++;
            if (failures >= 3) {
                set_online(false);
                ui_setup("Server antwortet nicht\n/v1/state fehlgeschlagen\nManifest wird erneut versucht ...");
            }
            if (failures == 20 && strlen(CONFIG_HOMEDISPLAY_ADAPTER_URL) == 0) {
                /* Adapter eventuell umgezogen: erneut per mDNS suchen. */
                discover();
            }
        }
        if (online) send_health(response, response_length);
        if (pending_verify && esp_timer_get_time() > verify_deadline) {
            snprintf(rollback_reason, sizeof(rollback_reason), "Keine Bestätigung");
            remember("rollback", rollback_reason);
            esp_ota_mark_app_invalid_rollback_and_reboot();
        }
        int wait = homedisplay_ui_page_visible() ? state_interval : idle_interval;
        if (!online) wait = failures > 10 ? 30 : 5;
        if (wait < 2) wait = 2;
        /* Kurz takten, damit ein Tipp oder ein Seitenwechsel nicht bis zum Ende des Intervalls liegen bleibt. */
        for (int elapsed = 0; elapsed < wait * 1000; elapsed += 120) {
            esp_task_wdt_reset();
            homedisplay_serial_poll();
            if (send_queued_action()) break;
            if (homedisplay_ui_take_refresh()) break;
            if (layout_reload_now) {
                layout_reload_now = false;
                pull_manifest(response, response_length);
                break;
            }
            if (online) fetch_live_cameras();
            vTaskDelay(pdMS_TO_TICKS(120));
        }
    }
}

void homedisplay_client_start(void)
{
    actions = xQueueCreate(8, sizeof(action_message_t));
    BaseType_t ok = xTaskCreate(client_task, "homedisplay", 12288, NULL, 4, NULL);
    if (ok != pdPASS) {
        ESP_LOGE(TAG, "Client-Task konnte nicht gestartet werden (Speicher)");
        homedisplay_ui_status("Fehler\nClient-Task: zu wenig Speicher");
    }
}
