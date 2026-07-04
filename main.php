<?php
/**
 * Plugin Name: Hotel Promotions System For WooCommerce
 * Description: ระบบโปรโมชั่นประจำเดือนสำหรับโรงแรม
 * Author: Jirakit Pawnsakunrungrot
 * Author URI: https://www.linkedin.com/in/sunny-jirakit
 * Plugin URI: https://github.com/sunny420x/woocommerce-hotel-promotions
 */

if (!defined('ABSPATH'))
    exit;

add_action('admin_menu', 'hotel_promotions_menu');

function hotel_promotions_menu()
{
    add_menu_page(
        'Hotel Promotions Settings', // Title ของหน้า
        'ระบบ Hotel promotions', // ชื่อเมนูที่โชว์ในแถบข้าง
        'manage_options', //สิทธิ์การเข้าถึง (Admin)
        'woocommerce-hotel-promotions-settings', // Slug ของหน้า
        'woocommerce_hotel_promotions_setting_page', // ฟังก์ชันที่ใช้พ่น HTML หน้า Setting
        'dashicons-admin-home', // ไอคอน
        '80' // ตำแหน่งเมนู
    );
}

register_activation_hook( __FILE__, 'hotel_promotions_plugin_install' );

function hotel_promotions_plugin_install() {
    global $wpdb;
    $monthly_promotion_table = $wpdb->prefix . 'monthly_promotion';
    $charset_collate = $wpdb->get_charset_collate();

    require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );

    $monthly_promotion = "CREATE TABLE $monthly_promotion_table (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        title VARCHAR(100) NOT NULL,
        start DATETIME NOT NULL,
        end DATETIME NOT NULL,
        rooms VARCHAR(200) NOT NULL,
        discount int(2) NOT NULL,
        status int(2) DEFAULT 0,
        PRIMARY KEY  (id)
    ) $charset_collate;";

    dbDelta( $monthly_promotion );
}

//Serve Styling.
function hotel_promotions_enqueue_assets()
{
    wp_enqueue_style(
        'woocommerce-hotel-promotions-style',
        plugins_url('/css/style.css', __FILE__),
        array(),
        time(),
        'all'
    );

    wp_enqueue_script(
        'hotel-promotions-js-handle',
        plugin_dir_url( __FILE__ ) . '/js/main.js',
        array(),
        time(),
        true
    );
}
add_action('wp_enqueue_scripts', 'hotel_promotions_enqueue_assets');
add_action('admin_enqueue_scripts', 'hotel_promotions_enqueue_assets');

add_filter('woocommerce_product_get_price', 'hotel_promotions_apply_discount_to_price', 10, 2);
add_filter('woocommerce_product_variation_get_price', 'hotel_promotions_apply_discount_to_price', 10, 2);
add_filter('woocommerce_get_price_html', 'hotel_promotions_display_discounted_price_html', 10, 2);
add_action('woocommerce_cart_calculate_fees', 'hotel_promotions_add_negative_discount_fee');

function hotel_promotions_apply_discount_to_price($price, $product)
{
    if (is_admin() && !wp_doing_ajax()) {
        return $price;
    }

    if (is_cart() || is_checkout() || is_wc_endpoint_url('view-order')) {
        return $price;
    }

    if (!class_exists('WC_Product') || !$product instanceof WC_Product) {
        return $price;
    }

    $discount = hotel_promotions_get_matching_discount($product->get_id());
    if ($discount === null || $discount <= 0) {
        return $price;
    }

    $base_price = (float) $price;
    $discounted_price = $base_price * (100 - $discount) / 100;
    return max(0, round($discounted_price, 2));
}

function hotel_promotions_display_discounted_price_html($price_html, $product)
{
    if (is_admin() && !wp_doing_ajax()) {
        return $price_html;
    }

    if (is_cart() || is_checkout() || is_wc_endpoint_url('view-order')) {
        return $price_html;
    }

    if (!class_exists('WC_Product') || !$product instanceof WC_Product) {
        return $price_html;
    }

    $discount = hotel_promotions_get_matching_discount($product->get_id());
    if ($discount === null || $discount <= 0) {
        return $price_html;
    }

    $regular_price = (float) $product->get_regular_price();
    if ($regular_price <= 0) {
        $regular_price = (float) $product->get_price();
    }

    $discounted_price = $regular_price * (100 - $discount) / 100;
    if ($discounted_price <= 0) {
        $discounted_price = 0;
    }

    return '<span class="hotel-promotion-price" style="display:inline-flex;align-items:center;gap:6px;flex-wrap:wrap;">' .
        '<del class="hotel-promotion-old-price" style="text-decoration:line-through;opacity:0.75;">' . wc_price($regular_price) . '</del>' .
        '<ins class="hotel-promotion-new-price" style="text-decoration:none;color:#d93025;font-weight:700;">' . wc_price($discounted_price) . '</ins>' .
        '</span>';
}

function hotel_promotions_add_negative_discount_fee($cart)
{
    if (is_admin() && !wp_doing_ajax()) {
        return;
    }

    $fee_name = __('Promotion discount', 'woocommerce-hotel-promotions');
    if (!empty($cart->fees)) {
        foreach ($cart->fees as $key => $fee) {
            if ($fee->name === $fee_name) {
                unset($cart->fees[$key]);
            }
        }
    }

    $total_discount = 0;
    foreach ($cart->get_cart() as $cart_item) {
        $product = $cart_item['data'];
        if (!class_exists('WC_Product') || !$product instanceof WC_Product) {
            continue;
        }

        $discount = hotel_promotions_get_matching_discount($product->get_id());
        if ($discount === null || $discount <= 0) {
            continue;
        }

        $line_total = (float) $cart_item['line_subtotal'];
        $discount_amount = $line_total * ($discount / 100);
        if ($discount_amount > 0) {
            $total_discount += $discount_amount;
        }
    }

    if ($total_discount > 0) {
        $cart->add_fee($fee_name, -$total_discount, false);
    }
}

function hotel_promotions_get_matching_discount($product_id)
{
    $promotions = getMonthlyPromotion(true);
    if (empty($promotions)) {
        return null;
    }

    $best_discount = 0;
    $now = current_time('timestamp');

    foreach ($promotions as $promotion) {
        $start = strtotime($promotion->start);
        $end = strtotime($promotion->end);

        if ($start === false || $end === false) {
            continue;
        }

        if ($now < $start || $now > $end) {
            continue;
        }

        $room_ids = hotel_promotions_parse_room_ids($promotion->rooms);
        if (in_array((string) $product_id, $room_ids, true) || in_array((int) $product_id, $room_ids, true)) {
            $discount = absint($promotion->discount);
            if ($discount > $best_discount) {
                $best_discount = $discount;
            }
        }
    }

    return $best_discount > 0 ? $best_discount : null;
}

function hotel_promotions_parse_room_ids($rooms)
{
    if (empty($rooms)) {
        return array();
    }

    $room_ids = array();
    foreach (explode(',', $rooms) as $room_id) {
        $room_id = trim($room_id);
        if ($room_id === '') {
            continue;
        }

        $room_ids[] = $room_id;
    }

    return $room_ids;
}

function getMonthlyPromotion($enabled = true) {
    global $wpdb;
    $monthly_promotion_table = $wpdb->prefix . 'monthly_promotion';
    if($enabled) {
        return $wpdb->get_results("SELECT * FROM $monthly_promotion_table WHERE status = 1 ORDER BY id DESC");
    }
    return $wpdb->get_results("SELECT * FROM $monthly_promotion_table ORDER BY id DESC");
}

function getMonthlyPromotionById($id) {
    global $wpdb;
    $monthly_promotion_table = $wpdb->prefix . 'monthly_promotion';
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM $monthly_promotion_table WHERE id = %d", $id));
}

function addPromotion($title, $start, $end, $discount, $rooms) {
    global $wpdb;
    $monthly_promotion_table = $wpdb->prefix . 'monthly_promotion';
    $wpdb->query($wpdb->prepare(
        "INSERT INTO $monthly_promotion_table(title, start, end, discount, rooms, status) VALUES(%s, %s, %s, %d, %s, %d)",
        $title,
        $start,
        $end,
        $discount,
        $rooms,
        1
    ));
    return 1;
}

function editPromotion($title, $start, $end, $discount, $rooms, $status, $id) {
    global $wpdb;
    $monthly_promotion_table = $wpdb->prefix . 'monthly_promotion';
    $wpdb->query($wpdb->prepare(
        "UPDATE $monthly_promotion_table SET title = %s, start = %s, end = %s, discount = %d, rooms = %s, status = %d WHERE id = %d",
        $title,
        $start,
        $end,
        $discount,
        $rooms,
        $status,
        $id
    ));
    return 1;
}

function woocommerce_hotel_promotions_setting_page()
{
    ?>
    <style>
        .leftside {
            width: 350px;
            background: #f8f8f8;
            height: max-content;
        }
        .leftside h1 {
            background: #009FE3;
            color: #fff;
            font-size: 16px;
            padding: 10px 20px;
            margin: 0;
        }
        .leftside a {
            padding: 10px 20px;
            font-size: 14px;
            background: #f8f8f8;
            color: #000;
            transition: .2s ease-in-out;
            display: block;
            width: 100%;
            text-decoration: none;
        }
        .leftside a:hover {
            background: #fff;
            cursor: pointer;
        }
        .container {
            width: 1200px;
            background: #fff; 
        }
        .container h1 {
            background: #555;
            color: #fff;
            font-size: 16px;
            padding: 10px 20px;
            margin: 0;
        }
        .container p {
            padding: 0;
        }
        .white-label-zone {
            width: calc(100% + 20px);
            height: auto;
            background: #fff;
            display: flex;
            margin: 0 0 0 -20px;
        }
        .white-label-zone h1,p {
            padding: 0 20px;
        }
    </style>
    <div class="white-label-zone no-print">
        <span style="padding: 60px 10px 60px 40px;float: left;font-size: 60px;">👑</span>
        <div style="padding: 20px 0;">
            <h1>WooCommerce Hotel Promotions</h1>
            <p>ระบบ Hotel Promotions สำหรับ WooCommerce บน WordPress ประกอบไปด้วย ระบบโปรโมชั่นประจำเดือนของห้องพักต่าง ๆ 
                <br>
                <strong>Github Repository:</strong> <a href="https://github.com/sunny420x/woocommerce-Hotel promotions" target="_blank">https://github.com/sunny420x/woocommerce-Hotel promotions</a>
            </p>
        </div>
    </div>
    <div class="wrap">
        <div style="display: flex;">
            <div class="leftside">
                <h1>WooCommerce Hotel promotions</h1>
                <a href="/wp-admin/admin.php?page=woocommerce-hotel-promotions-settings&option=monthly_promotion">🗓️ รายการโปรโมชั่นประจำเดือน</a>
            </div>
            <div class="container">
                <?php
                if(isset($_GET['option']) && $_GET['option'] == "monthly_promotion") {
                    if(isset($_GET['id']) && !empty($_GET['id'])) {
                        $id = sanitize_text_field($_GET['id']);
                        $promotion = getMonthlyPromotionById($id);
                        $start = new DateTimeImmutable($promotion->start);
                        $end = new DateTimeImmutable($promotion->end);

                        if(isset($_POST['editPromotion'])) {
                            $title = sanitize_text_field( $_POST['title'] );
                            $start = sanitize_text_field( $_POST['start'] );
                            $end = sanitize_text_field( $_POST['end'] );
                            $rooms = sanitize_text_field( $_POST['rooms'] );
                            $status = sanitize_text_field( $_POST['status'] );
                            $discount_percent = sanitize_text_field( $_POST['discount_percent'] );

                            editPromotion($title, $start, $end, $discount_percent, $rooms, $status, $id);

                            wp_redirect("admin.php?page=woocommerce-hotel-promotions-settings&option=monthly_promotion&id=$id");
                            exit();
                        }
                    ?>
                        <h1>จัดการโปรโมชั่น <?=$promotion->title?></h1>
                        <div style="padding: 25px 25px 25px 25px">
                            <form action="" method="post">

                                <label for="title">หัวข้อ:</label><br>
                                <input type="text" name="title" id="title" style="width: 100%;" value="<?=$promotion->title?>">
                                <br>
                                <br>
                                <label for="status">สถานะ:</label><br>
                                <select name="status" id="status">
                                    <option value="0" <?php selected($promotion->status, 0); ?>>ปิดใช้งาน</option>
                                    <option value="1" <?php selected($promotion->status, 1); ?>>เปิดใช้งาน</option>
                                </select>
                                <br>
                                <br>
                                <div style="display: flex;">
                                    <div style="width: 50%;">                
                                        <label for="start">วันที่เริ่มโปรโมชั่น:</label><br>
                                        <input type="date" name="start" id="start" style="width: 100%;" value="<?=$start->format('Y-m-d')?>">
                                    </div>
                                    <div style="width: 50%;">
                                        <label for="start">วันสิ้ดสุดโปรโมชั่น:</label><br>
                                        <input type="date" name="end" id="end" style="width: 100%;" value="<?=$end->format('Y-m-d')?>"><br>
                                    </div>
                                </div>
                                <br>
                                <label for="discount_percent">ส่วนลด:</label><br>
                                <input type="number" name="discount_percent" id="discount_percent" value="<?=$promotion->discount?>"> % <br>
                                <h2>ห้องพัก/กิจกรรมที่เข้าร่วมโปรโมชั่น:</h2>
                                <input type="text" name="rooms" style="width: 100%;" value="<?=$promotion->rooms?>" />
                                <br>
                                <div style="height: 400px; overflow: auto;">
                                    <?php
                                    $args = array(
                                        'status'  => 'publish',
                                        'limit'   => -1, // -1 pulls all items
                                        'orderby' => 'name',
                                        'order'   => 'ASC',
                                    );
                                    $all_products = wc_get_products($args);
                                    $rooms = explode(",", $promotion->rooms);
                                    foreach ($all_products as $product) {
                                        if ($product->get_type() == 'variable') {
                                            $variations = $product->get_available_variations();
                                            
                                            foreach ($variations as $variation) {
                                                $variation_id = $variation['variation_id'];
                                                $is_checked = false;
            
                                                if (!empty($rooms) && in_array($variation_id, $rooms)) {
                                                    $is_checked = true;
                                                }
                    
                                                $attribute_labels = [];
                                                foreach ($variation['attributes'] as $key => $value) {
                                                    $attr_name = str_replace('attribute_', '', $key);
                                                    $attr_name = wc_attribute_label($attr_name); 
                                                    $attribute_labels[] = $attr_name . ': ' . ucfirst($value);
                                                }
                                                $attributes_text = implode(', ', $attribute_labels);
                                                ?>
                                                <p>
                                                    <input 
                                                        type="checkbox" 
                                                        name="room[<?php echo esc_attr($variation_id); ?>]" 
                                                        value="<?php echo esc_attr($variation_id); ?>" 
                                                        <?php checked($is_checked, true); ?> 
                                                        onchange="initProduct();"
                                                    />
                                                    <?php echo esc_html($product->get_title()) . ' (' . esc_html(urldecode($attributes_text)) . ')'; ?>
                                                </p>
                                                <?php
                                            }
                                        } else {
                                            $is_checked = false;
                                            if (!empty($rooms) && in_array($product->get_id(), $rooms)) {
                                                $is_checked = true;
                                            }
                                        ?>
                                            <p><input type="checkbox" name="room[<?=$product->get_id()?>]" value="<?=$product->get_id()?>" <?php if($is_checked) { echo "checked"; } ?> onchange="initProduct();" /><?php echo esc_html($product->get_title()); ?></p>
                                        <?php
                                        }
                                        ?>
                                    <?php
                                    }
                                    ?>
                                </div>
                                <script>
                                    function initProduct() {
                                        const checkedBoxes = document.querySelectorAll('input[type="checkbox"]:checked');
                                        let items = []
                                        checkedBoxes.forEach(item => {
                                            items.push(item.value)
                                        })
                                        document.getElementsByName('rooms')[0].value = items.join(",");
                                    }
                                </script>
                                <input type="submit" name="editPromotion" class="button button-primary" value="บันทึกการเปลี่ยนแปลง">
                            </form>
                    <?php
                        exit;
                    }

                    if(isset($_GET['addPromotion'])) {
                        if(isset($_POST['addPromotionAction'])) {
                            $title = sanitize_text_field( $_POST['title'] );
                            $start = sanitize_text_field( $_POST['start'] );
                            $end = sanitize_text_field( $_POST['end'] );
                            $rooms = sanitize_text_field( $_POST['rooms'] );
                            $discount_percent = sanitize_text_field( $_POST['discount_percent'] );

                            addPromotion($title, $start, $end, $discount_percent, $rooms);
                        }
                    ?>
                        <h1>เพิ่มโปรโมชั่น</h1>
                        <div style="padding: 25px 25px 25px 25px">
                            <form action="" method="post">
                                <label for="title">หัวข้อ:</label><br>
                                <input type="text" name="title" id="title" style="width: 100%;">
                                <br>
                                <br>
                                <div style="display: flex;">
                                    <div style="width: 50%;">                
                                        <label for="start">วันที่เริ่มโปรโมชั่น:</label><br>
                                        <input type="date" name="start" id="start" style="width: 100%;">
                                    </div>
                                    <div style="width: 50%;">
                                        <label for="start">วันสิ้ดสุดโปรโมชั่น:</label><br>
                                        <input type="date" name="end" id="end" style="width: 100%;"><br>
                                    </div>
                                </div>
                                <br>
                                <label for="discount_percent">ส่วนลด:</label><br>
                                <input type="number" name="discount_percent" id="discount_percent"> % <br>
                                <h2>ห้องพัก/กิจกรรมที่เข้าร่วมโปรโมชั่น:</h2>
                                <input type="text" name="rooms" style="width: 100%;"/>
                                <br>
                                <div style="height: 400px; overflow: auto;">
                                    <?php
                                    $args = array(
                                        'status'  => 'publish',
                                        'limit'   => -1, // -1 pulls all items
                                        'orderby' => 'name',
                                        'order'   => 'ASC',
                                    );
                                    $all_products = wc_get_products($args);
                                    $rooms = [];
                                    foreach ($all_products as $product) {
                                        if ($product->get_type() == 'variable') {
                                            $variations = $product->get_available_variations();
                                            
                                            foreach ($variations as $variation) {
                                                $variation_id = $variation['variation_id'];
                                                $is_checked = false;
            
                                                if (!empty($rooms) && in_array($variation_id, $rooms)) {
                                                    $is_checked = true;
                                                }
                    
                                                $attribute_labels = [];
                                                foreach ($variation['attributes'] as $key => $value) {
                                                    $attr_name = str_replace('attribute_', '', $key);
                                                    $attr_name = wc_attribute_label($attr_name); 
                                                    $attribute_labels[] = $attr_name . ': ' . ucfirst($value);
                                                }
                                                $attributes_text = implode(', ', $attribute_labels);
                                                ?>
                                                <p>
                                                    <input 
                                                        type="checkbox" 
                                                        name="room[<?php echo esc_attr($variation_id); ?>]" 
                                                        value="<?php echo esc_attr($variation_id); ?>" 
                                                        <?php checked($is_checked, true); ?> 
                                                        onchange="initProduct();"
                                                    />
                                                    <?php echo esc_html($product->get_title()) . ' (' . esc_html(urldecode($attributes_text)) . ')'; ?>
                                                </p>
                                                <?php
                                            }
                                        } else {
                                            $is_checked = false;
                                            if (!empty($rooms) && in_array($product->get_id(), $rooms)) {
                                                $is_checked = true;
                                            }
                                        ?>
                                            <p><input type="checkbox" name="room[<?=$product->get_id()?>]" value="<?=$product->get_id()?>" <?php if($is_checked) { echo "checked"; } ?> onchange="initProduct();" /><?php echo esc_html($product->get_title()); ?></p>
                                        <?php
                                        }
                                        ?>
                                    <?php
                                    }
                                    ?>
                                </div>
                                <script>
                                    function initProduct() {
                                        const checkedBoxes = document.querySelectorAll('input[type="checkbox"]:checked');
                                        let items = []
                                        checkedBoxes.forEach(item => {
                                            items.push(item.value)
                                        })
                                        document.getElementsByName('rooms')[0].value = items.join(",");
                                    }
                                </script>
                                <input type="submit" value="เพิ่มโปรโมชั่นใหม่" name="addPromotionAction" class="button">
                            </form>
                    <?php
                        exit;
                    }

                    $monthly_promotions = getMonthlyPromotion(false);
                ?>
                <h1>โปรโมชั่นประจำเดือน <a class="button button-small button-primary" href="admin.php?page=woocommerce-hotel-promotions-settings&option=monthly_promotion&addPromotion">เพิ่มโปรโมชั่นใหม่</a></h1>
                <div style="padding: 25px 25px 25px 25px">
                    <table class="wp-list-table widefat fixed striped">
                        <thead>
                            <th>ชื่อหัวข้อโปรโมชั่น</th>
                            <th>เริ่มวันที่</th>
                            <th>ถึงวันที่</th>
                            <th>สถานะ</th>
                            <th>จัดการ</th>
                        </thead>
                        <tbody>
                        <?php
                        foreach($monthly_promotions as $row) {
                        ?>
                        <tr>
                            <td><?=$row->title?></td>
                            <td><?=$row->start?></td>
                            <td><?=$row->end?></td>
                            <td>
                            <?php if($row->status == 1) { ?>
                            <span class="badge primary">เปิดใช้งานอยู่</span>
                            <?php
                            } else { 
                            ?>
                            <span class="badge danger">ปิดใช้งานแล้ว</span>
                            <?php
                            }
                            ?>
                            <td><a href="admin.php?page=woocommerce-hotel-promotions-settings&option=monthly_promotion&id=<?=$row->id?>" class="button button-small button-outline-primary">แก้ไข</a></td>
                        </tr>
                        <?php
                        }
                        ?>
                        </tbody>
                    </table>
                </div>
                <?php
                } else {
                ?>
                <h1>คู่มือการใช้งาน</h1>
                <div style="padding: 0 25px 25px 25px">
                   <h2>วิธีการติดตั้ง</h2>
                    <p>
                        สามารถติดตั้งปลั้กอินนี้ได้โดยการดาวน์โหลดไฟล์นี้จาก Github หน้านี้ และอัพโหลดลงในหน้า /wp-admin/plugin-install.php หลังจากอัพโหลด 
                        และเปิดใช้งาน (Activate) ระบบจะทำการสร้างตารางและคอลัมน์ใหม่จากตารางเดิมโดยอัตโนมัติ
                    </p>
                </div>
                <?php
                }
                ?>
            </div>
        </div>
    </div>
<?php
}
?>