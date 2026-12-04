<?php
if (! defined('ABSPATH')) exit; // Exit if accessed directly
//version 1.4: Add voucher
ini_set('pcre.backtrack_limit', 10000000); //phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
if (!function_exists('str_contains')) {
	function str_contains($haystack, $needle)
	{
		return $needle !== '' && mb_strpos($haystack, $needle) !== false;
	}
}
if (! function_exists('str_ends_with')) {
	function str_ends_with(string $haystack, string $needle): bool
	{
		$needle_len = strlen($needle);
		return ($needle_len === 0 || 0 === substr_compare($haystack, $needle, -$needle_len));
	}
}
class Yeepdf_Create_PDF
{
	function __construct()
	{
		add_filter('wp_mail_content_type', array($this, 'set_content_type'));
		add_filter('upload_mimes', array($this, 'mime_types'));
		add_action('init', array($this, 'load_custom_template_woo'));
		add_filter('pdf_before_render_datas', array($this, 'shortcode_multi_images'));
	}
	function shortcode_multi_images($data_send_settings_download)
	{
		if (isset($data_send_settings_download['html']) && $data_send_settings_download['html'] != "") {
			$message = $data_send_settings_download['html'];
			if (preg_match_all('/\[yeepdf_images(?:\s+width="([^"]+)")?(?:\s+height="([^"]+)")?\](.*?)\[\/yeepdf_images\]/s', $message, $matches, PREG_SET_ORDER)) {
				foreach ($matches as $match) {
					// Only accept a numeric size (rendered in px) or "auto"; anything else
					// (e.g. a value with a quote, used to break out of the attribute) → auto.
					$width  = (!empty($match[1]) && is_numeric(trim($match[1]))) ? (trim($match[1]) . "px") : "auto";
					$height = (!empty($match[2]) && is_numeric(trim($match[2]))) ? (trim($match[2]) . "px") : "auto";
					$imageUrls = preg_split('/\s+|<br\s*\/?>|,/', trim($match[3]));
					$imageUrls = array_filter($imageUrls);
					$imagesHtml = "";
					foreach ($imageUrls as $url) {
						$url = esc_url(trim($url));
						if (!empty($url)) {
							$imagesHtml .= "<img src='" . esc_attr($url) . "' width='" . esc_attr($width) . "' height='" . esc_attr($height) . "' > ";
						}
					}
					$message = str_replace($match[0], $imagesHtml, $message);
				}
				$data_send_settings_download["html"] = $message;
			}
		}
		return $data_send_settings_download;
	}
	public static function cover_array_to_css($array)
	{
		$result = implode(PHP_EOL, array_map(
			function ($v, $k) {
				if ($k == "font-family") {
					$v = "'" . $v . "', sans-serif;";
				}
				if ($k == "background-color" && ($v == "transparent" || $v == "none" || $v == "")) {
					$k = "";
					$v = "";
				}
				return sprintf("%s: %s;", $k, $v);
			},
			$array,
			array_keys($array)
		));
		$result = str_replace('"', "'", $result);
		return $result;
	}
	/**
	 * Remove mPDF's internal object marker (Mpdf::OBJECT_IDENTIFIER, the bytes BB A4 AC,
	 * i.e. the characters U+00BB U+00A4 U+00AC) from HTML before it reaches mPDF.
	 *
	 * mPDF treats text that starts with this marker as a serialized internal object
	 * ("type=...,objattr=..."). It must never come from document content: a submitted
	 * value written as the characters or as entities (&#187;&#164;&#172;, &raquo;...)
	 * turns back into the raw marker once mPDF decodes entities and, for a core font,
	 * converts UTF-8 to cp1252. Template HTML never legitimately contains this
	 * three-character sequence.
	 */
	public static function strip_mpdf_object_marker($html)
	{
		$html = (string) $html;
		$amp  = '&(?:amp;)*';
		$c1 = '(?:\\xC2\\xBB|\\xBB|' . $amp . '(?:raquo|#0*187|#x0*bb);)';
		$c2 = '(?:\\xC2\\xA4|\\xA4|' . $amp . '(?:curren|#0*164|#x0*a4);)';
		$c3 = '(?:\\xC2\\xAC|\\xAC|' . $amp . '(?:not|#0*172|#x0*ac);)';
		$pattern = '/' . $c1 . $c2 . $c3 . '/i';
		do {
			$previous = $html;
			$html = preg_replace($pattern, '', $html);
		} while ($html !== null && $html !== $previous);
		return $html === null ? '' : $html;
	}
	function load_custom_template_woo()
	{
		add_filter('template_include', array($this, 'template_include'), 99);
	}
	function template_include($template)
	{
		if (isset($_GET['pdf_preview'])) { //phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ($_GET['pdf_preview'] == "preview") { //phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$template = YEEPDF_CREATOR_BUILDER_PATH . "preview.php";
			}
			if (file_exists($template)) {
				return $template;
			}
		} else {
			return $template;
		}
	}
	function set_content_type()
	{
		return "text/html";
	}
	function mime_types($mimes)
	{
		$mimes['json'] = 'text/plain';
		return $mimes;
	}
	public static function pdf_creator_get_header_footer($attrs, $template = "header")
	{
		if (!function_exists('str_get_html')) {
			include YEEPDF_CREATOR_BUILDER_PATH . "libs/simple_html_dom.php";
		}
		$data_attrs = shortcode_atts(array(
			"id_template"    => "",
			"type"           => "preview",
			"name"           => "pdf_name",
			"html"           => "",
			"woo_order_id"   => "",
			"woo_shortcode"  => true,
			"datas"          => array(),
			"return_html"    => false,
			"password"       => "",
			"params"         => array()
		), $attrs);
		$id_template = $data_attrs["id_template"];
		return self::get_html($id_template, $data_attrs["datas"], $template);
	}
	public static function pdf_creator_preview($attrs)
	{
		$data_attrs = shortcode_atts(array(
			"id_template"    => "",
			"type"           => "preview",
			"name"           => "pdf_name",
			"html"           => "",
			"woo_order_id"   => "",
			"woo_shortcode"  => true,
			"datas"          => array(),
			"return_html"    => false,
			"password"       => "",
			"save_dropbox"   => false,
			"voucher_id"     => null,
			"params"         => array()
		), $attrs);
		if (!function_exists('str_get_html')) {
			include YEEPDF_CREATOR_BUILDER_PATH . "libs/simple_html_dom.php";
		}
		$upload_dir = wp_upload_dir();
		$data_orders = array();
		$id_template = $data_attrs["id_template"];
		$settings = get_post_meta($id_template, '_builder_pdf_settings', true);
		if (!is_array($settings)) {
			$settings = array("dpi" => 96, "size" => "A4", "orientation" => "P", "show_page" => "");
		}
		$orientation = $settings["orientation"];
		//woocommecre
		if ($data_attrs["woo_order_id"] != "" && $data_attrs["woo_order_id"] != 0) {
			$data_orders = explode(",", $data_attrs["woo_order_id"]);
			if ($data_attrs["woo_shortcode"]) {
				if (class_exists('Yeepdf_Addons_Woocommerce_Shortcodes')) {
					$order_shortcode = new Yeepdf_Addons_Woocommerce_Shortcodes();
					$order_shortcode->set_order_id($data_orders[0], $data_attrs["voucher_id"]);
				}
			}
		}
		$id = self::get_html($id_template, $data_attrs["datas"]);
		//show header
		$html_header = "";
		if (isset($settings["header"]) && $settings["header"] != "") {
			$data_send_settings = array(
				"id_template" => $settings["header"],
				"type" => "html",
				"name" => "name",
				"datas" => $data_attrs["datas"],
				"return_html" => true,
				"header_footer" => true
			);
			$header = self::pdf_creator_get_header_footer($data_send_settings, "header");
			ob_start();
?>
			<htmlpageheader name="page-header">
				<?php echo $header; // phpcs:ignore WordPress.Security.EscapeOutput 
				?>
			</htmlpageheader>
			<?php
			$html_header = ob_get_clean();
			if (ob_get_length() > 0) {
				ob_clean();
			}
		}
		//show footer
		$html_footer = "";
		if (isset($settings["footer"]) && $settings["footer"] != "") {
			$data_send_settings = array(
				"id_template" => $settings["footer"],
				"type" => "html",
				"name" => "name",
				"datas" => $data_attrs["datas"],
				"return_html" => true,
				"header_footer" => true
			);
			$footer = self::pdf_creator_get_header_footer($data_send_settings, "footer");
			ob_start();
			?>
			<htmlpagefooter name="page-footer">
				<?php echo $footer; // phpcs:ignore WordPress.Security.EscapeOutput 
				?>
			</htmlpagefooter>
		<?php
			$html_footer = ob_get_clean();
			if (ob_get_length() > 0) {
				ob_clean();
			}
		}
		if ($data_attrs["return_html"]) {
			return $html_header . $id . $html_footer;
		}
		$defaultConfig = (new Mpdf\Config\ConfigVariables())->getDefaults();
		$fontDirs = $defaultConfig['fontDir'];
		$fontData  = Yeepdf_Settings_Main::get_list_fonts();
		$google_fonts = get_option("pdf_custom_fonts", array());
		$google_fonts = apply_filters("pdf_custom_fonts", $google_fonts); //phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$size = $settings["size"];
		$sizes = explode(",", $size);
		if (count($sizes) > 1) {
			$size = $sizes;
		}
		$font_family = get_post_meta($id_template, "_builder_pdf_settings_font_family", true);
		if (!$font_family) {
			$font_family = "dejavu sans";
		}
		$mpdf = new \Mpdf\Mpdf([
			'mode' => 'utf-8',
			'format' => $size,
			'margin_left' => 0,
			'margin_right' => 0,
			'margin_top' => 0,
			'margin_bottom' => 0,
			'margin_header' => 0,
			'margin_footer' => 0,
			'debugfonts' => false,
			'debug' => false,
			'useActiveForms' => true,
			'orientation' => $orientation,
			'fontDir' => array_merge($fontDirs, [
				$upload_dir["basedir"] . '/pdfs/fonts',
			]),
			'fontdata' => $fontData + $google_fonts,
			'tempDir' => $upload_dir["basedir"] . '/pdfs/tmp',
			'default_font' => $font_family,
		]);
		if (is_rtl()) {
			$mpdf->SetDirectionality('rtl');
			$mpdf->autoScriptToLang = true;
			$mpdf->autoLangToFont = true;
		}
		if (isset($settings["disable_active_form"]) && $settings["disable_active_form"] == "yes") {
			$mpdf->useActiveForms = false;
		}
		ob_start();
		//show header
		if ($data_attrs["type"] == "preview") {
			echo $html_header;  // phpcs:ignore WordPress.Security.EscapeOutput
		}
		include YEEPDF_CREATOR_BUILDER_PATH . "pdf-templates/header.php";
		?>
		<style type="text/css">
			<?php
			if (isset($settings["css"])) {
				echo wp_kses_post($settings["css"]);
			}
			do_action("yeepdf_add_css", $data_attrs);
			?>
		</style>
		<?php
		if (count($data_orders) > 1) {
			$i = 1;
			foreach ($data_orders as $order_id) {
				$order_shortcode->set_order_id($order_id, $data_attrs["voucher_id"]);
				$id = self::get_html($id_template, $data_attrs["datas"]);
				echo do_shortcode($id); // phpcs:ignore WordPress.Security.EscapeOutput	
				if ($i < count($data_orders)) {
					echo wp_kses_post('<div class="page_break"></div>');
				}
				$i++;
			}
		} else {
			if ($data_attrs["html"] == "") {
				echo do_shortcode($id); // phpcs:ignore WordPress.Security.EscapeOutput			
			} else {
				$message = do_shortcode($data_attrs["html"]);
				echo str_replace("data---image", "data:image", $message); // phpcs:ignore WordPress.Security.EscapeOutput		
			}
		}
		include YEEPDF_CREATOR_BUILDER_PATH . "pdf-templates/footer.php";
		if ($data_attrs["type"] == "preview") {
			echo $html_footer;  // phpcs:ignore WordPress.Security.EscapeOutput
		}
		$html = ob_get_clean();
		if (ob_get_length() > 0) {
			ob_clean();
		}
		// Convert PDF elements to images
		if (strpos($html, 'yeepdf-pdf-to-image') !== false) {
			if (!function_exists('str_get_html')) {
				include YEEPDF_CREATOR_BUILDER_PATH . "libs/simple_html_dom.php";
			}
			$dom = str_get_html($html);
			if ($dom) {
				$pdf_images_changed = false;
				foreach ($dom->find('img.yeepdf-pdf-to-image') as $img) {
					$pdf_url = $img->getAttribute('src');
					if (!empty($pdf_url) && strtolower(pathinfo(wp_parse_url($pdf_url, PHP_URL_PATH), PATHINFO_EXTENSION)) === 'pdf') {
						$image_urls = self::convert_pdf_to_images($pdf_url);
						if (!empty($image_urls)) {
							$new_html = '';
							$style = $img->getAttribute('style');
							$width = $img->getAttribute('width');
							$height = $img->getAttribute('height');
							foreach ($image_urls as $img_url) {
								$new_html .= '<img src="' . esc_url($img_url) . '"';
								if (!empty($style)) {
									$new_html .= ' style="' . esc_attr($style) . '"';
								}
								if (!empty($width)) {
									$new_html .= ' width="' . esc_attr($width) . '"';
								}
								if (!empty($height)) {
									$new_html .= ' height="' . esc_attr($height) . '"';
								}
								$new_html .= ' />';
							}
							$img->outertext = $new_html;
							$pdf_images_changed = true;
						}
					}
				}
				if ($pdf_images_changed) {
					$html = $dom->save();
				}
			}
		}
		preg_match_all('/<img[^>]+src=["\']([^"\']+)["\']/', $html, $matches);
		$imgExt = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'];
		$html = preg_replace_callback(
			'/<img[^>]+src=["\']([^"\']+\.(?:' . implode('|', $imgExt) . '))["\'][^>]*>/i',
			function ($m) use ($imgExt) {
				$url = $m[1];
				$parsed = wp_parse_url($url);
				if (!$parsed || empty($parsed['path'])) {
					return $m[0];
				}
				$ext = strtolower(pathinfo($parsed['path'], PATHINFO_EXTENSION));
				if (!in_array($ext, $imgExt, true)) {
					return $m[0];
				}
				$site_host = wp_parse_url(home_url(), PHP_URL_HOST);
				$url_host  = isset($parsed['host']) ? $parsed['host'] : '';
				if ($url_host === $site_host) {
					$upload_dir = wp_get_upload_dir();
					if (str_starts_with($url, $upload_dir['baseurl'])) {
						$relative = str_replace($upload_dir['baseurl'], '', $url);
						$local_path = $upload_dir['basedir'] . $relative;
						return str_replace($url, $local_path, $m[0]);
					}
				}
				return $m[0];
			},
			$html
		);
		if (isset($data_attrs["password"]) && $data_attrs["password"] != "") {
			$mpdf->SetProtection(array(), $data_attrs["password"], $data_attrs["password"]);
		}
		if (isset($settings["watermark_text"]) && $settings["watermark_text"] != "") {
			$mpdf->SetWatermarkText(new \Mpdf\WatermarkText($settings["watermark_text"]));
			$mpdf->showWatermarkText = true;
		}
		if (isset($settings["watermark_img"]) && $settings["watermark_img"] != "") {
			$mpdf->SetWatermarkImage(
				$settings["watermark_img"],
			);
			$mpdf->showWatermarkImage = true;
		}
		if ($data_attrs["html"] != "") {
			$html = preg_replace('/<img(?![^>]*src\s*=\s*["\'][^"\']+["\'])[^>]*>/i', '', $html);
		}
		// Security: never let document HTML carry mPDF's internal object marker.
		$html = self::strip_mpdf_object_marker($html);
		switch ($data_attrs["type"]) {
			case "download":
				$mpdf->WriteHTML($html);
				$mpdf->OutputHttpDownload($data_attrs["name"] . ".pdf");
				break;
			case "upload":
				$upload_dir = Yeepdf_Settings_Main::maybe_add_random_dir();
				$path_name = $upload_dir["path"] . $data_attrs["name"] . ".pdf";
				$url_name  = $upload_dir["url"] . $data_attrs["name"] . ".pdf";
				if (file_exists($path_name)) {
					wp_delete_file($path_name);
				}
				$mpdf->WriteHTML($html);
				$output = $mpdf->Output($path_name, "F");
				update_option("pdf_download_last", $url_name);
				$dropbox_token = get_option("pdf_creator_dropbox_token", "");
				if ($dropbox_token != "" && $data_attrs["save_dropbox"]) {
					Yeepdf_Dropbox_API::uppload_files($path_name, $data_attrs["name"] . ".pdf");
				}
				do_action("yeepdf_after_save_pdf", $path_name, $url_name);
				return array("path" => $path_name, "url" => $url_name);
				break;
			case "html":
				//preview
				$html = str_replace("data---image", "data:image", $html);
				//$html = apply_filters("yeepdf_output_html",$html,$data_attrs);
				echo $html; // phpcs:ignore WordPress.Security.EscapeOutput
				break;
			default:
				//preview
				$html = str_replace("data---image", "data:image", $html);

				$html = apply_filters("yeepdf_output_html", $html, $data_attrs);
				$mpdf->WriteHTML($html);
				$mpdf->Output($data_attrs["name"] . ".pdf", "I");
				break;
		}
	}
	public static function get_html($id_template, $datas = "", $footer = false)
	{
		$html = "";
		$data_json = get_post_meta($id_template, 'data_email', true);
		if (is_array($data_json)) {
			$data_json = $data_json;
		} else {
			$data_json = json_decode($data_json, true);
		}
		if (!$data_json) {
			return;
		}
		$container = $data_json["container"];
		$data_contents = $data_json["rows"];
		$datas_builder = apply_filters("yeepdf_builder_block_html", array());
		$class = "container";
		if ($footer) {
			$class = "container-" . $footer;
		}
		$html = "";
		ob_start();
		?>
		<style>
			<?php
			if ($footer == false) {
			?>body {
				background-color: <?php echo esc_attr($container["background-color"]) ?> !important;
			}

			@page {
				margin: <?php echo esc_attr($container["padding-top"]) ?> <?php echo esc_attr($container["padding-right"]) ?> <?php echo esc_attr($container["padding-bottom"]) ?> <?php echo esc_attr($container["padding-left"]) ?>;
				<?php
				if (isset($container["background-image"])) {
					echo wp_kses_post("background-image: " . $container["background-image"] . ";");
					echo wp_kses_post("background-repeat: " . $container["background-repeat"] . ";");
					echo wp_kses_post("background-size: " . $container["background-size"] . ";");
					echo wp_kses_post("background-position: " . $container["background-position"] . ";");
				}
				if (isset($container["background-color"])) {
					echo wp_kses_post("background-color: " . $container["background-color"] . ";");
				}
				?>
			}

			<?php
			}
			?>.<?php echo esc_attr($class) ?> {
				<?php
				unset($container["padding-top"]);
				unset($container["padding-right"]);
				unset($container["padding-bottom"]);
				unset($container["padding-left"]);
				unset($container["background-image"]);
				unset($container["background-color"]);
				$container_css = self::cover_array_to_css($container);
				echo wp_kses_post($container_css);
				?>
			}

			.<?php echo esc_attr($class) ?>,
			body,
			table,
			select,
			input,
			div,
			p {
				<?php
				if (isset($container["font-size"])) {
					echo wp_kses_post("font-size: " . $container["font-size"] . ";");
				}
				if (isset($container["font-family"])) {
					echo wp_kses_post("font-family: " . $container["font-family"] . ";");
				}
				if (isset($container["font-color"])) {
					echo wp_kses_post("font-family: " . $container["font-color"] . ";");
				}
				?>
			}
		</style>
		<div class="wap" width="100%" style="margin: 0 auto;">
			<div class="<?php echo esc_attr($class) ?>" style="margin: 0 auto;">
				<?php
				$row_id = 1;
				foreach ($data_contents as $row) {
					$row_columns = $row["columns"];
					if (isset($row["condition"])) {
						$row_condition = $row["condition"];
					} else {
						$row_condition = '';
					}
					$show_row = self::is_logic($row_condition, $datas);
					$row_style = self::cover_array_to_css($row["style"]);
					if ($show_row) {
				?>
						<div class="container-row" style="width:100%;">
							<div class="row" style="<?php echo ($row_style); // phpcs:ignore WordPress.Security.EscapeOutput 
													?>">
								<?php
								$i = 0;
								foreach ($row_columns as $column) {
									switch ($row["type"]) {
										case "row2":
											$col_width = "50%";
											break;
										case "row3":
											if ($i == 0) {
												$col_width = "65%";
											} else {
												$col_width = "35%";
											}
											break;
										case "row33":
											if ($i == 0) {
												$col_width = "80%";
											} else {
												$col_width = "20%";
											}
											break;
										case "row4":
											if ($i == 0) {
												$col_width = "35%";
											} else {
												$col_width = "65%";
											}
											break;
										case "row44":
											if ($i == 0) {
												$col_width = "20%";
											} else {
												$col_width = "80%";
											}
											break;
										case "row5":
											$col_width = "33.33%";
											break;
										case "row6":
											$col_width = "25%";
											break;
										case "row7":
											$col_width = "19.99%";
											break;
										case "row8":
											$col_width = "16.66%";
											break;
										case "row9":
											$col_width = "14.28%";
											break;
										default:
											$col_width = "100%";
											break;
									}
									if (isset($container["font-color"])) {
										unset($container["font-color"]);
									}
									$column_css = self::cover_array_to_css($container);
								?>
									<div class="col col-<?php echo esc_attr($row_id . "-" . $i) ?>" style="width: <?php echo esc_attr($col_width); ?>">
										<div class="col-container">
											<?php
											$elements = $column["elements"];
											if (count($elements) < 1) {
												echo '&nbsp;'; // phpcs:ignore WordPress.Security.EscapeOutput
											} else {
												foreach ($elements as $element) {
													$element_html = self::cover_type_element_to_html($element, $datas_builder, $datas);
													echo $element_html; // phpcs:ignore WordPress.Security.EscapeOutput
												}
											}
											?>
										</div>
									</div>
								<?php
									$i++;
								} ?>
								<div class="clear"></div>
							</div>
						</div>
				<?php
					}
					$row_id++;
				}
				?>
			</div>
		</div>
<?php
		$html = ob_get_clean();
		return $html;
	}

	public static function convert_pdf_to_images($pdf_url_or_path)
	{
		if (empty($pdf_url_or_path)) {
			return array();
		}

		$pdf_path = '';
		if (strpos($pdf_url_or_path, 'http') === 0) {
			$upload_dir = wp_upload_dir();
			if (strpos($pdf_url_or_path, $upload_dir['baseurl']) === 0) {
				$pdf_path = str_replace($upload_dir['baseurl'], $upload_dir['basedir'], $pdf_url_or_path);
			} else {
				$site_url = site_url();
				$parsed_site = wp_parse_url($site_url);
				$parsed_pdf = wp_parse_url($pdf_url_or_path);
				if (isset($parsed_pdf['host']) && $parsed_pdf['host'] === $parsed_site['host']) {
					$pdf_path = ABSPATH . ltrim($parsed_pdf['path'], '/');
				}
			}
		} else {
			$pdf_path = $pdf_url_or_path;
		}

		if (empty($pdf_path) || !file_exists($pdf_path)) {
			// Security: only fetch URLs that belong to this site (the uploads/same-host
			// cases resolved to a local path above). Never fetch an arbitrary remote host
			// supplied in a submitted [yeepdf_images] value — that is a server-side request
			// forgery primitive. wp_safe_remote_get() also refuses internal/private hosts.
			$parsed_pdf  = wp_parse_url($pdf_url_or_path);
			$parsed_site = wp_parse_url(site_url());
			$same_host   = isset($parsed_pdf['host'], $parsed_site['host']) && strcasecmp($parsed_pdf['host'], $parsed_site['host']) === 0;
			if (strpos($pdf_url_or_path, 'http') === 0 && $same_host) {
				$response = wp_safe_remote_get($pdf_url_or_path, array('timeout' => 15));
				$body     = is_wp_error($response) ? '' : wp_remote_retrieve_body($response);
				if ($body !== '') {
					$temp_pdf = wp_tempnam('yeepdf-');
					if ($temp_pdf && file_put_contents($temp_pdf, $body) !== false) { //phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
						$pdf_path = $temp_pdf;
					}
				}
			}
		}

		if (empty($pdf_path) || !file_exists($pdf_path)) {
			return array();
		}

		$upload_dir = wp_upload_dir();
		$cache_dir = $upload_dir['basedir'] . '/yeepdf_cache/';
		$cache_url = $upload_dir['baseurl'] . '/yeepdf_cache/';
		if (!file_exists($cache_dir)) {
			wp_mkdir_p($cache_dir);
		}

		$file_hash = md5($pdf_url_or_path . filemtime($pdf_path));
		$image_urls = array();

		$existing_files = glob($cache_dir . $file_hash . '_page_*.png');
		if (!empty($existing_files)) {
			natsort($existing_files);
			foreach ($existing_files as $file) {
				$image_urls[] = str_replace($cache_dir, $cache_url, $file);
			}
			if (isset($temp_pdf) && file_exists($temp_pdf)) {
				@unlink($temp_pdf);
			}
			return $image_urls;
		}

		if (class_exists('Imagick')) {
			try {
				$imagick = new Imagick();
				$imagick->setResolution(150, 150);
				$imagick->readImage($pdf_path);
				$num_pages = $imagick->getNumberImages();
				for ($i = 0; $i < $num_pages; $i++) {
					$imagick->setIteratorIndex($i);
					$imagick->setImageFormat('png');
					$dest_filename = $file_hash . '_page_' . $i . '.png';
					$dest_path = $cache_dir . $dest_filename;
					$imagick->writeImage($dest_path);
					$image_urls[] = $cache_url . $dest_filename;
				}
				$imagick->clear();
				$imagick->destroy();
			} catch (Exception $e) {
				error_log('YeePDF Imagick conversion failed: ' . $e->getMessage());
			}
		} else {
			error_log('YeePDF: Imagick is not installed/enabled on this server.');
		}

		if (isset($temp_pdf) && file_exists($temp_pdf)) {
			@unlink($temp_pdf);
		}

		if (empty($image_urls)) {
			$image_urls[] = YEEPDF_ELEMENTOR_PDF_PLUGIN_URL . 'images/your-image.png';
		}

		return $image_urls;
	}

	public static function cover_type_element_to_html($element, $datas_builder, $datas = array())
	{
		$result = "";
		$html = "";
		$datas_builder = $datas_builder["block"];
		$type = $element["type"];
		if (!isset($datas_builder[$type])) {
			return "";
		}
		$inner_attr = $element["inner_attr"];
		$container_style = self::cover_array_to_css($element["container_style"]);
		$inner_style = $element["inner_style"];
		if (isset($element["condition"])) {
			$element_condition = $element["condition"];
		} else {
			$element_condition = '';
		}
		if ($type == "table") {
			$html_el = str_get_html($datas_builder[$type]["builder_table"]);
		} else {
			$html_el = str_get_html($datas_builder[$type]["builder"]);
		}
		$show = self::is_logic($element_condition, $datas);
		if ($show) {
			$text_v = "";
			$html_el->find('.builder-elements-content', 0)->setAttribute("style", $container_style);
			foreach ($inner_attr as $key => $attrs) {
				foreach ($attrs as $k => $v) {
					if (!is_array($v)) {
						$v = do_shortcode($v);
					}
					switch ($type) {
						case "qrcode":
							if ($k == "html_hide") {
								$html_el->find($key, 0)->removeClass('hidden');
								$html_el->find($key, 0)->innertext = '<div class="text-content"><img class="qrcode" src="[yeepdf_qrcode_new]' . wp_strip_all_tags($v) . '[/yeepdf_qrcode_new]" /></div>';
							} elseif ($k == "html" || $k == "html_not_change") {
								$html_el->find($key, 0)->remove();
							} else {
								$html_el->find($key, 0)->setAttribute($k, $v);
							}
							break;
						case "barcode":
							if ($k == "html_hide") {
								$html_el->find($key, 0)->removeClass('hidden');
								$html_el->find($key, 0)->innertext = '<div class="text-content"><img src="[yeepdf_barcode_new]' . wp_strip_all_tags($v) . '[/yeepdf_barcode_new]" /></div>';
							} elseif ($k == "html" || $k == "html_not_change") {
								$html_el->find($key, 0)->remove();
							} else {
								$html_el->find($key, 0)->setAttribute($k, $v);
							}
							break;
						case "image":
							if ($attrs["data-type"] == 1) {
								$change_data = str_replace('"', "'", $attrs["data-field"]);
								$html_el->find("img", 0)->setAttribute("src", $change_data);
							} else {
								if ($v != "") {
									$html_el->find($key, 0)->setAttribute($k, $v);
								}
							}
							break;
						case "pdf":
							if ($html_el->find("img", 0)) {
								$html_el->find("img", 0)->addClass("yeepdf-pdf-to-image");
							}
							if ($attrs["data-type"] == 1) {
								$change_data = str_replace('"', "'", $attrs["data-field"]);
								if ($html_el->find("img", 0)) {
									$html_el->find("img", 0)->setAttribute("src", $change_data);
								}
							} else {
								if ($v != "") {
									$html_el->find($key, 0)->setAttribute($k, $v);
								}
							}
							break;
						case "signature":
							if ($attrs["data-field"] != "") {
								$change_data = str_replace('"', "'", $attrs["data-field"]);
								$html_el->find("img", 0)->setAttribute("src", $change_data);
							} else {
								if ($v != "") {
									$html_el->find($key, 0)->setAttribute($k, $v);
								}
							}
							break;
						case "table":
							if ($k == "html_hide_table") {
								$clean = preg_replace([
									'/<input[^>]*>/i',
									'/<select\b[^>]*>.*?<\/select>/is',
									'/<textarea\b[^>]*>.*?<\/textarea>/is',
									'/<sider-quick-compose-btn\b[^>]*>.*?<\/sider-quick-compose-btn>/is',
									'/<div[^>]*class="[^"]*rc-handle[^"]*"[^>]*>.*?<\/div>/is'
								], '', $v);
								$html_el->find($key, 0)->__set("innertext", $clean);
							}
							break;;
						case "form_select":
							if ($k == "value_select") {
								$options = '';
								foreach ($v as $k_o => $v_o) {
									$options .= '<option value="' . $v_o["value"] . '">' . $v_o["text"] . '</option>';
								}
								$html_el->find("select", 0)->__set("innertext", $options);
								$name = "yeepdf_select_" . wp_rand(1000, 999999);
								$html_el->find("select", 0)->setAttribute("name", $name);
							} else {
								$html_el->find($key, 0)->__set("innertext", $v);
							}
							break;
						case "form_checkbox":
							if ($k == "value_checkbox") {
								$checkbox = '';
								foreach ($v as $k_o => $v_o) {
									$name = wp_rand(1000, 999999);
									$checkbox .= ' <input name="yeeaddons_checkbox_' . $name . '" type="checkbox" value="' . $v_o["value"] . '" /> ' . $v_o["text"];
								}
								$html_el->find($key, 0)->__set("innertext", $checkbox);
							} else {
								$html_el->find($key, 0)->__set("innertext", $v);
							}
							break;
						case "form_radio":
							if ($k == "value_radio") {
								$checkbox = '';
								$name = wp_rand(1000, 999999);
								foreach ($v as $k_o => $v_o) {
									$checkbox .= ' <input name="yeeaddons_radio_' . $name . '" type="radio" value="' . $v_o["value"] . '" /> ' . $v_o["text"];
								}
								$html_el->find($key, 0)->__set("innertext", $checkbox);
							} else {
								$html_el->find($key, 0)->__set("innertext", $v);
							}
							break;
						case "form_text":
							if ($k == "value") {
								$name = "yeepdf_text_" . wp_rand(1000, 999999);
								$html_el->find("input", 0)->setAttribute("name", $name);
								$html_el->find("input", 0)->setAttribute("value", $v);
							} else {
								$html_el->find($key, 0)->__set("innertext", $v);
							}
							break;
						case "form_textarea":
							if ($k == "text") {
								$html_el->find($key, 0)->innertext = $v;
								$name = "yeepdf_textarea_" . wp_rand(1000, 999999);
								$html_el->find("textarea", 0)->setAttribute("name", $name);
							} else {
								$html_el->find($key, 0)->__set("innertext", $v);
							}
							break;
						case "order_detail":
							if ($k == "html_hide") {
								$html_el->find($key, 0)->removeClass('hidden');
								$table = $v;
								$table = preg_replace('/<td[^>]*\bhidden\b[^>]*>.*?<\/td>/is', '', $table);
								$table = preg_replace('/<th[^>]*\bhidden\b[^>]*>.*?<\/th>/is', '', $table);
								$table = preg_replace('/<tfoot[^>]*\bhidden\b[^>]*>.*?<\/tfoot>/is', '', $table);
								$html_el->find($key, 0)->__set("innertext", $table);
							} elseif ($k == "html") {
								$html_el->find($key, 0)->remove();
							}
							break;
						default:
							//text
							if ($k == "html_hide") {
								if ($type == "rotate") {
									if ($v != "") {
										$text_v = $v;
									}
								} else {
									$html_el->find($key, 0)->removeClass('hidden');
									$html_el->find($key, 0)->innertext = $v;
								}
							} elseif ($k == "html") {
								$html_el->find($key, 0)->remove();
							} elseif ($k == "text-rotate") {
								$text_v = self::get_data("html", $attrs);
								$table = '<table><tr><td text-rotate="' . $v . '">' . $text_v . '</td></tr></table>';
								$html_el->find(".text-content-data", 0)->removeClass('hidden');
								$html_el->find(".text-content-data", 0)->__set("innertext", $table);
							} else {
								$html_el->find($key, 0)->setAttribute($k, $v);
							}
							$html_el = apply_filters("yeepdf_html_type_" . $type, $html_el, $element, $datas_builder, $datas);
							break;
					}
				}
			}
			$html_el = apply_filters("yeepdf_html_type", $html_el, $element, $datas_builder, $datas);
			$html_el = str_get_html($html_el);
			if ($type == "table") {
				//don't set
			} else {
				foreach ($inner_style as $key => $style) {
					if ($key == ".text-content") {
						$key = ".text-content-data";
					}
					$in_style = self::cover_array_to_css($style);
					foreach ($html_el->find($key) as $html_el_inner) {
						$html_el_inner->setAttribute("style", $in_style);
					}
				}
			}
			return $html_el;
		}
		return $html;
	}
	public static function get_data($key, $datas)
	{
		if (isset($datas[$key])) {
			return $datas[$key];
		} else {
			return "";
		}
	}
	public static function is_logic($conditional, $datas = null, $test = false)
	{
		if (isset($_GET["woo_order"])) { //phpcs:ignore WordPress.Security.NonceVerification.Recommended
			//woo download
		} else {
			if (isset($_GET["pdf_preview"])) { //phpcs:ignore WordPress.Security.NonceVerification.Recommended
				return true;
			}
		}
		if ($conditional != "") {
			$conditional = rawurldecode($conditional);
			$conditional = json_decode($conditional, true);
			if (isset($conditional["conditional"]) && count($conditional["conditional"]) > 0) {
				$check = array();
				foreach ($conditional["conditional"] as $condition) {
					$name = $condition["name"];
					if ($name == "") {
						continue;
					}
					if (strpos($name, "{") === false) {
						$name = '[' . $name . ']';
					}
					$rule = $condition["rule"];
					$value = $condition["value"];
					if (is_array($value)) {
						$value = implode(",", $value);
					}
					if ($value != "") {
						$value = str_replace('""', "", $value);
					}
					if (isset($datas[$name])) {
						$data_value = $datas[$name];
						if (is_array($datas[$name])) {
							$data_value = implode(",", $datas[$name]);
						}
					} else {
						$data_value = do_shortcode($name);
					}
					switch ($rule) {
						case "is":
							if ($value == $data_value) {
								$check[] = true;
							}
							break;
						case "isnot":
							if ($value != $data_value) {
								$check[] = true;
							}
							break;
						case 'greater_than':
							if ($data_value > $value) {
								$check[] = true;
							}
							break;
						case 'less_than':
							if ($data_value < $value) {
								$check[] = true;
							}
							break;
						case 'contains':
							if (str_contains($data_value, $value)) {
								$check[] = true;
							}
							break;
						case 'not_contains':
							if (!str_contains($data_value, $value)) {
								$check[] = true;
							}
							break;
						case 'starts_with':
							if (str_starts_with($data_value, $value)) {
								$check[] = true;
							}
							break;
						case 'ends_with':
							if (str_ends_with($data_value, $value)) {
								$check[] = true;
							}
							break;
					}
				}
				if ($conditional["logic"] == "all") {
					if (count($check) == count($conditional["conditional"])) {
						if ($conditional["type"] == "show") {
							return true;
						} else {
							return false;
						}
					} else {
						if ($conditional["type"] == "show") {
							return false;
						} else {
							return true;
						}
					}
				} else {
					if (count($check) > 0) {
						if ($conditional["type"] == "show") {
							return true;
						} else {
							return false;
						}
					} else {
						if ($conditional["type"] == "show") {
							return false;
						} else {
							return true;
						}
					}
				}
			}
		}
		return true;
	}
}
new Yeepdf_Create_PDF;
