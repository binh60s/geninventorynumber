# Cập nhật GenInventoryNumber trên máy chủ GLPI

## Phạm vi

Bản cập nhật này chỉ thay hai tệp:

- `inc/generation.class.php`
- `hook.php`

Không cần sửa SQL thủ công. Bảng bộ đếm theo Category được plugin tự tạo khi lần đầu đánh số CCDC. Không cần restart Apache/PHP sau khi thay tệp.

## 1. Xác định thư mục plugin và sao lưu

Chạy bằng tài khoản có quyền đọc/ghi thư mục plugin:

```bash
find /var/www/html/glpi/plugins -maxdepth 4 -type f -path '*/geninventorynumber/inc/generation.class.php' -print
```

Từ kết quả, xác định đúng thư mục plugin. Ví dụ bên dưới dùng:

```bash
PLUGIN_DIR=/var/www/html/glpi/plugins/geninventorynumber
cd "$PLUGIN_DIR"
STAMP=$(date +%Y%m%d_%H%M%S)
cp -a inc/generation.class.php "inc/generation.class.php.bak.$STAMP"
cp -a hook.php "hook.php.bak.$STAMP"
```

Nếu đường dẫn thực tế khác, thay `PLUGIN_DIR` cho đúng.

## 2. Tải hai tệp từ GitHub

Repository là private nên cần GitHub Personal Access Token có quyền đọc Contents của repository. Không ghi token trực tiếp vào lệnh hoặc file.

```bash
read -rsp "GitHub token (Contents: read-only): " GH_TOKEN
echo
export GH_TOKEN
BRANCH=feature/ccdcbanghe-category-counters
API=https://api.github.com/repos/binh60s/geninventorynumber/contents

curl -fsSL \
  -H "Authorization: Bearer $GH_TOKEN" \
  -H "Accept: application/vnd.github.raw" \
  "$API/inc/generation.class.php?ref=$BRANCH" \
  -o /tmp/generation.class.php.new

curl -fsSL \
  -H "Authorization: Bearer $GH_TOKEN" \
  -H "Accept: application/vnd.github.raw" \
  "$API/hook.php?ref=$BRANCH" \
  -o /tmp/hook.php.new
```

Kiểm tra file tải về trước khi thay:

```bash
head -n 3 /tmp/generation.class.php.new
head -n 3 /tmp/hook.php.new
php -l /tmp/generation.class.php.new
php -l /tmp/hook.php.new
```

Cả hai lệnh `php -l` phải báo `No syntax errors detected`. Nếu không, dừng và không thay file.

## 3. Cài đặt

```bash
install -o www-data -g www-data -m 0644 /tmp/generation.class.php.new "$PLUGIN_DIR/inc/generation.class.php"
install -o www-data -g www-data -m 0644 /tmp/hook.php.new "$PLUGIN_DIR/hook.php"

php -l "$PLUGIN_DIR/inc/generation.class.php"
php -l "$PLUGIN_DIR/hook.php"
unset GH_TOKEN
```

Nếu plugin đang dùng owner/group khác, giữ owner/group hiện tại thay vì áp dụng `www-data`.

## 4. Kiểm tra sau cập nhật

1. Mở GLPI và xác nhận plugin GenInventoryNumber vẫn đang kích hoạt.
2. Kiểm tra cấu hình dòng Generic Object CCDC vẫn bật đánh số.
3. Trên một CCDC thử nghiệm có Category Bàn và `otherserial` trống, dùng Generate. Mã tiếp theo dự kiến là `BAN_010` nếu 9 mã cũ vẫn là BAN001–BAN009.
4. Thử Regenerate trên một tài sản thử nghiệm có Category Ghế; mã dự kiến là `GHE_009`.
5. Chỉ thử ghi đè trên tài sản thử nghiệm; không chạy Regenerate hàng loạt trên 18 tài sản hiện hữu.
6. Xác nhận các loại tài sản khác vẫn dùng template gốc.

Bảng bộ đếm chỉ được tạo khi có lần Generate/Regenerate CCDC đầu tiên. Có thể kiểm tra sau lần thử:

```sql
SHOW TABLES LIKE 'glpi_plugin_geninventorynumber_category_counters';

SELECT itemtype, category_id, last_number, date_mod
FROM glpi_plugin_geninventorynumber_category_counters
ORDER BY itemtype, category_id;
```

## 5. Rollback

Nếu kiểm tra không đạt, khôi phục bản sao lưu đã tạo ở bước 1:

```bash
cp -a "$PLUGIN_DIR/inc/generation.class.php.bak.$STAMP" "$PLUGIN_DIR/inc/generation.class.php"
cp -a "$PLUGIN_DIR/hook.php.bak.$STAMP" "$PLUGIN_DIR/hook.php"
php -l "$PLUGIN_DIR/inc/generation.class.php"
php -l "$PLUGIN_DIR/hook.php"
```

Không xóa bảng counter khi rollback nếu đã phát sinh mã mới; giữ bảng để tránh mất dấu các số đã cấp. Việc khôi phục hai tệp sẽ đưa logic về bản trước cập nhật, còn các số đã cấp vẫn phải được giữ nguyên trong `otherserial`.
