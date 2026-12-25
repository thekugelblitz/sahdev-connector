<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

class ProductDomainCatalogService
{
    private static ?array $cachedProducts = null;
    private static ?array $cachedProductGroups = null;
    private static ?array $cachedDomainPricing = null;
    private static ?array $cachedCurrencies = null;

    /**
     * Determine relevant products/services and domains based on local analysis of user query.
     */
    public static function determineContext(string $messageText, ?int $clientId = null): string
    {
        try {
            $currency = self::resolveCurrency($clientId);
            $userLower = mb_strtolower(trim($messageText));
            $systemUrl = self::getWhmcsSystemUrl();

            $isCatalogEnabled = (bool) ChatService::getChatSetting('client_chat_ds_catalog', 1);
            $isDomainPricingEnabled = (bool) ChatService::getChatSetting('client_chat_ds_domain_pricing', 1);

            $output = [];

            // 1. Check for Domain Intent & TLD inquiries
            if ($isDomainPricingEnabled && self::hasDomainIntent($userLower)) {
                $domainContext = self::buildDomainContext($userLower, $currency, $systemUrl);
                if (!empty($domainContext)) {
                    $output[] = $domainContext;
                }
            }

            // 2. Check for Products & Services inquiries (Presales & Tech specs)
            if ($isCatalogEnabled) {
                $productContext = self::buildProductContext($userLower, $currency, $systemUrl, $clientId);
                if (!empty($productContext)) {
                    $output[] = $productContext;
                }
            }

            if (empty($output)) {
                return '';
            }

            return implode("\n\n", $output);
        } catch (\Throwable $e) {
            ModuleLogger::error('catalog_service', 'Error in determineContext: ' . $e->getMessage());
            return '';
        }
    }

    /** "INR (₹)": the currency this client pays in. */
    public static function currencyText(?int $clientId): string
    {
        $c = self::resolveCurrency($clientId);

        return trim((string) ($c['code'] ?? '') . ' (' . trim((string) ($c['prefix'] ?? '') . ' ' . (string) ($c['suffix'] ?? '')) . ')');
    }

    /** Whether the listed prices hold tax, from WHMCS's own tax settings; '' when tax is off or cannot be read. */
    private static function taxText(): string
    {
        try {
            $c = Capsule::table('tblconfiguration')->whereIn('setting', ['TaxEnabled', 'TaxType'])->pluck('value', 'setting')->all();
        } catch (\Throwable $e) {
            return '';
        }
        if (!in_array((string) ($c['TaxEnabled'] ?? ''), ['on', '1'], true)) {
            return '';
        }

        return ($c['TaxType'] ?? '') === 'Inclusive' ? "\nThese prices include tax." : "\nTax may be added to these prices at checkout.";
    }

    /**
     * 6.10.23: every plan that can be ordered and matches one of the words (all plans when none matches), cheapest first,
     * one line each, in the client's currency. For ticket answers: no sales wording, and it says when plans are left out.
     */
    public static function priceList(string $query, ?int $clientId = null, int $limit = 25): string
    {
        $currency = self::resolveCurrency($clientId);
        $text = mb_strtolower(trim($query));
        $words = array_diff(preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [], ['the', 'a', 'an', 'and', 'or', 'for', 'with', 'in', 'of', 'to', 'plan', 'plans', 'price', 'prices', 'hosting', 'server', 'cheapest', 'best']);
        $rows = [];
        foreach (self::getActiveProducts((int) $currency['id']) as $p) {
            $hay = mb_strtolower($p['name'] . ' ' . $p['group_name'] . ' ' . $p['group_headline'] . ' ' . $p['description']);
            $score = count(array_filter($words, function ($w) use ($hay) { return mb_strpos($hay, (string) $w) !== false; }));
            $month = INF;
            foreach (['monthly' => 1, 'quarterly' => 3, 'semiannually' => 6, 'annually' => 12, 'biennially' => 24, 'triennially' => 36] as $cycle => $months) {
                if ((float) ($p['pricing'][$cycle] ?? 0) > 0) {
                    $month = (float) $p['pricing'][$cycle] / $months;
                    break;
                }
            }
            $about = trim((string) preg_replace('/\s*\n\s*\* /', '; ', ltrim(self::cleanDescription($p['description']), ' *')));
            $rows[] = ['score' => $score, 'month' => $month, 'line' => '- ' . $p['name'] . ' (' . $p['group_name'] . '): '
                . self::formatPricingString($p['pricing'], (string) ($currency['prefix'] ?? ''), (string) ($currency['suffix'] ?? '')) . ($about !== '' ? '. ' . $about : '')];
        }
        $matched = array_values(array_filter($rows, function ($r) { return $r['score'] > 0; }));
        $list = $matched ?: $rows;
        usort($list, function ($a, $b) { return $b['score'] <=> $a['score'] ?: $a['month'] <=> $b['month']; });
        $left = max(0, count($list) - $limit);
        $list = array_slice($list, 0, $limit);
        usort($list, function ($a, $b) { return $a['month'] <=> $b['month']; });
        $out = 'PLANS IN ' . self::currencyText($clientId) . ($words && !$matched ? ', no plan matches these words, so all are listed' : '') . ", cheapest first:\n"
            . ($list ? implode("\n", array_column($list, 'line')) : 'none can be ordered now')
            . ($left ? "\n({$left} more plans are left out; ask with other words.)" : '') . self::taxText();
        $domains = $text !== '' && self::hasDomainIntent($text) ? self::buildDomainContext($text, $currency, self::getWhmcsSystemUrl()) : '';

        return $out . ($domains !== '' ? "\n\n" . $domains : '');
    }

    /**
     * Check if query has domain-related intent
     */
    private static function hasDomainIntent(string $text): bool
    {
        $domainKeywords = [
            'domain', 'domains', 'tld', 'tlds', 'register', 'registration', 'transfer',
            'whois', 'nameserver', 'nameservers', 'dns', 'renew domain', 'buy domain',
            'domain price', 'domain cost', 'free domain'
        ];

        foreach ($domainKeywords as $kw) {
            if (mb_strpos($text, $kw) !== false) {
                return true;
            }
        }

        // Check for specific TLD mentions like .com, .net, .org, .in, .io, .co, .xyz, etc.
        if (preg_match('/\b\.(com|net|org|in|io|co|xyz|info|biz|app|dev|me|online|tech|shop|site|cloud|ai|store)\b/i', $text)) {
            return true;
        }

        return false;
    }

    /**
     * Build domain pricing and registration guidance context
     */
    private static function buildDomainContext(string $text, array $currency, string $systemUrl): string
    {
        $domains = self::getActiveDomainPricing($currency['id']);
        if (empty($domains)) {
            return '';
        }

        // Determine if user asked for a specific extension
        $requestedTlds = [];
        foreach ($domains as $d) {
            $ext = mb_strtolower($d['extension']);
            if (mb_strpos($text, $ext) !== false || mb_strpos($text, ltrim($ext, '.')) !== false) {
                $requestedTlds[] = $d;
            }
        }

        // If specific TLDs requested, prioritize them; otherwise show top TLDs (up to 8)
        $tldsToShow = !empty($requestedTlds) ? $requestedTlds : array_slice($domains, 0, 8);

        $curPrefix = $currency['prefix'] ?? '$';
        $curSuffix = $currency['suffix'] ?? '';

        $lines = [];
        $lines[] = "=== ACTIVE DOMAIN REGISTRATION & TLD PRICING (Official Catalog) ===";
        $lines[] = "Domain Search & Registration Link: " . ($systemUrl ? "{$systemUrl}/cart.php?a=add&domain=register" : "cart.php?a=add&domain=register");
        $lines[] = "Available Active TLDs & Rates (Registration per 1 Year):";

        // The flags only say an extra is offered for the ending. Its price is one per currency, and only 0 means free.
        $extraPrices = self::domainAddonPrices((int) $currency['id']);
        foreach ($tldsToShow as $tld) {
            $priceStr = $tld['price'] > 0 ? "{$curPrefix}{$tld['price']}{$curSuffix}/yr" : "Included with eligible annual plans";
            $addons = [];
            foreach (['dns' => 'DNS Management', 'email' => 'Email Forwarding', 'idprotection' => 'ID Protection'] as $key => $label) {
                if (!empty($tld[$key])) {
                    $p = $extraPrices[$key] ?? null;
                    $addons[] = $label . ($p === null ? '' : ($p > 0 ? ' ' . $curPrefix . number_format($p, 2, '.', '') . $curSuffix . '/yr' : ' free'));
                }
            }
            $addonStr = !empty($addons) ? " (extras the client can add: " . implode(', ', $addons) . ")" : "";

            $lines[] = "- {$tld['extension']}: {$priceStr}{$addonStr}";
        }

        $lines[] = "DIRECT ACTION: Direct visitors to search and register available domains using: [Register Domain]({$systemUrl}/cart.php?a=add&domain=register)";

        return implode("\n", $lines);
    }

    /**
     * Build product catalog context based on local determination
     */
    private static function buildProductContext(string $text, array $currency, string $systemUrl, ?int $clientId = null): string
    {
        $allProducts = self::getActiveProducts($currency['id']);
        if (empty($allProducts)) {
            return '';
        }

        $matchedProducts = [];
        $matchedReason = '';

        // 1. Detect if logged in client wants to upgrade an active service
        if ($clientId && (mb_strpos($text, 'upgrade') !== false || mb_strpos($text, 'switch plan') !== false || mb_strpos($text, 'need more') !== false)) {
            $activeServices = self::getClientActiveServices($clientId);
            if (!empty($activeServices)) {
                $matchedReason = "Client requested plan upgrade for active service";
                // Find products in the same group or higher tier
                foreach ($activeServices as $svc) {
                    $pkgId = (int) $svc->packageid;
                    $currentProduct = $allProducts[$pkgId] ?? null;
                    if ($currentProduct) {
                        $gid = $currentProduct['gid'];
                        foreach ($allProducts as $p) {
                            if ($p['gid'] == $gid && $p['id'] != $pkgId) {
                                $matchedProducts[$p['id']] = $p;
                            }
                        }
                    }
                }
            }
        }

        // 2. Keyword & Group Intent Matching
        if (empty($matchedProducts)) {
            $groupKeywords = [
                'wordpress' => ['wordpress', 'wp ', 'wp-'],
                'vps'       => ['vps', 'virtual private', 'cloud server', 'compute', 'kvm', 'root server'],
                'dedicated' => ['dedicated', 'bare metal', 'dedicated server'],
                'reseller'  => ['reseller', 'whm', 'cpanel accounts'],
                'shared'    => ['shared', 'cpanel', 'plesk', 'starter', 'basic hosting', 'web hosting', 'personal hosting'],
                'email'     => ['email hosting', 'business email', 'mailbox', 'webmail'],
            ];

            foreach ($groupKeywords as $category => $keywords) {
                foreach ($keywords as $kw) {
                    if (mb_strpos($text, $kw) !== false) {
                        $matchedReason = "Category inquiry: {$category}";
                        foreach ($allProducts as $p) {
                            $haystack = mb_strtolower($p['name'] . ' ' . $p['group_name'] . ' ' . $p['description']);
                            if (mb_strpos($haystack, $kw) !== false || mb_strpos(mb_strtolower($p['group_name']), $category) !== false) {
                                $matchedProducts[$p['id']] = $p;
                            }
                        }
                        break 2;
                    }
                }
            }
        }

        // 3. Technical Specs Query (RAM, CPU, NVMe, Storage, Backup, SSL, PHP)
        if (empty($matchedProducts)) {
            $techKeywords = [
                'ram' => ['ram', 'memory', 'gb ram'],
                'cpu' => ['cpu', 'core', 'vcore', 'ghz'],
                'storage' => ['storage', 'disk', 'nvme', 'ssd', 'space'],
                'bandwidth' => ['bandwidth', 'traffic', 'unmetered'],
                'ssl' => ['free ssl', 'letsencrypt', 'ssl certificate'],
                'backup' => ['backup', 'snapshots', 'daily backup'],
                'php' => ['php 8', 'php version', 'nodejs', 'python'],
            ];

            $matchedTech = [];
            foreach ($techKeywords as $type => $kwList) {
                foreach ($kwList as $kw) {
                    if (mb_strpos($text, $kw) !== false) {
                        $matchedTech[] = $type;
                        break;
                    }
                }
            }

            if (!empty($matchedTech)) {
                $matchedReason = "Technical specification inquiry: " . implode(', ', $matchedTech);
                // Filter products that explicitly highlight specs in description
                foreach ($allProducts as $p) {
                    $desc = mb_strtolower($p['description']);
                    foreach ($matchedTech as $tech) {
                        if (mb_strpos($desc, $tech) !== false || mb_strpos($desc, 'gb') !== false || mb_strpos($desc, 'cpu') !== false) {
                            $matchedProducts[$p['id']] = $p;
                            break;
                        }
                    }
                }
            }
        }

        // 4. Product Name Direct Matching
        if (empty($matchedProducts)) {
            foreach ($allProducts as $p) {
                $pNameLower = mb_strtolower($p['name']);
                if (mb_strpos($text, $pNameLower) !== false) {
                    $matchedReason = "Direct product name mention: {$p['name']}";
                    $matchedProducts[$p['id']] = $p;
                    // Also include other plans in same group for comparison
                    foreach ($allProducts as $sibling) {
                        if ($sibling['gid'] == $p['gid']) {
                            $matchedProducts[$sibling['id']] = $sibling;
                        }
                    }
                    break;
                }
            }
        }

        // 5. Presales / Recommendation / Pricing Intent
        $isSalesInquiry = preg_match('/\b(price|pricing|cost|how much|plans|packages|recommend|buy|order|purchase|compare|features|best plan)\b/i', $text);
        if (empty($matchedProducts) && $isSalesInquiry) {
            $matchedReason = "General presales recommendation inquiry";
            // Group products by group and take top 1-2 from each active group (limit to 6 total)
            $byGroup = [];
            foreach ($allProducts as $p) {
                $byGroup[$p['gid']][] = $p;
            }
            foreach ($byGroup as $gid => $items) {
                foreach (array_slice($items, 0, 2) as $item) {
                    $matchedProducts[$item['id']] = $item;
                    if (count($matchedProducts) >= 6) break 2;
                }
            }
        }

        // 6. Do not inject random catalog plans on unrelated questions (e.g. email setup, invoices, greetings)
        if (empty($matchedProducts)) {
            $isGeneralInquiry = preg_match('/\b(what do you (have|offer)|show me|catalog|services|options|hosting plans|products)\b/i', $text);
            if ($isGeneralInquiry) {
                $matchedReason = "Active catalog overview";
                $matchedProducts = array_slice($allProducts, 0, 3, true);
            } else {
                return '';
            }
        }

        // Cap to max 4 products to prevent prompt bloat while giving rich details
        $productsToFormat = array_slice($matchedProducts, 0, 4, true);

        return self::formatProductsContext($productsToFormat, $currency, $systemUrl, $matchedReason);
    }

    /**
     * Format active products into structured, high-value Markdown for LLM
     */
    private static function formatProductsContext(array $products, array $currency, string $systemUrl, string $reason): string
    {
        $curPrefix = $currency['prefix'] ?? '$';
        $curSuffix = $currency['suffix'] ?? '';

        $lines = [];
        $lines[] = "=== ACTIVE PRODUCTS & SERVICES CATALOG (Verified Active, Non-Hidden) ===";
        $lines[] = "Local Determination Focus: {$reason}";
        $lines[] = "SALES DIRECTIVE: Help the visitor choose the best solution by explaining technical specs, suitability, and benefits. Always offer direct 1-click cart links for recommended plans.";

        foreach ($products as $p) {
            $pid = (int) $p['id'];
            $cartUrl = $systemUrl ? "{$systemUrl}/cart.php?a=add&pid={$pid}" : "cart.php?a=add&pid={$pid}";
            $priceStr = self::formatPricingString($p['pricing'] ?? [], $curPrefix, $curSuffix);
            $cleanDesc = self::cleanDescription($p['description'] ?? '');

            $lines[] = "\n--- [Product ID: {$pid}] {$p['name']} ---";
            $lines[] = "Group/Category: {$p['group_name']}";
            if (!empty($p['group_headline'])) {
                $lines[] = "Category Focus: {$p['group_headline']}";
            }
            $lines[] = "Pricing: {$priceStr}";
            $lines[] = "Order Cart URL: [Order {$p['name']}]({$cartUrl})";
            if (!empty($cleanDesc)) {
                $lines[] = "Technical Specs & Features:\n" . $cleanDesc;
            }
        }

        $lines[] = "\nIMPORTANT RULE: Only recommend or quote products listed above. Never invent unlisted plans or fake prices. Direct all orders to the provided [Order ...]({$systemUrl}/cart.php?a=add&pid=...) links.";

        return implode("\n", $lines);
    }

    /**
     * Format price string with available billing cycles
     */
    private static function formatPricingString(array $pricing, string $prefix, string $suffix): string
    {
        if (empty($pricing)) {
            return "Free / Custom Quote";
        }

        $cycles = [];
        if (isset($pricing['monthly']) && $pricing['monthly'] > 0) {
            $cycles[] = "{$prefix}{$pricing['monthly']}{$suffix}/mo";
        }
        if (isset($pricing['annually']) && $pricing['annually'] > 0) {
            $cycles[] = "{$prefix}{$pricing['annually']}{$suffix}/yr";
        }
        if (isset($pricing['semiannually']) && $pricing['semiannually'] > 0 && empty($cycles)) {
            $cycles[] = "{$prefix}{$pricing['semiannually']}{$suffix}/6-mo";
        }
        if (isset($pricing['biennially']) && $pricing['biennially'] > 0 && count($cycles) < 2) {
            $cycles[] = "{$prefix}{$pricing['biennially']}{$suffix}/2-yr";
        }

        if (empty($cycles)) {
            if (isset($pricing['monthly']) && $pricing['monthly'] == 0) {
                return "Free";
            }
            return "Contact Sales for Pricing";
        }

        return implode(' | ', $cycles);
    }

    /**
     * Clean HTML/formatting from product description into readable bullets
     */
    private static function cleanDescription(string $raw): string
    {
        $text = html_entity_decode($raw, ENT_QUOTES, 'UTF-8');
        // Convert <br>, <li>, <p> to newlines
        $text = preg_replace('/<(?:br|\/li|\/p)\s*\/?>/i', "\n", $text);
        $text = strip_tags($text);
        $lines = preg_split('/[\r\n]+/', $text);

        $cleanBullets = [];
        foreach ($lines as $line) {
            $line = trim($line, " \t\n\r\0\x0B-•*");
            if (!empty($line) && mb_strlen($line) > 2) {
                $cleanBullets[] = "  * " . $line;
                if (count($cleanBullets) >= 6) break; // Keep concise
            }
        }

        return implode("\n", $cleanBullets);
    }

    /**
     * Query all active, non-hidden products from tblproducts and tblproductgroups
     */
    public static function getActiveProducts(int $currencyId): array
    {
        if (self::$cachedProducts !== null && isset(self::$cachedProducts[$currencyId])) {
            return self::$cachedProducts[$currencyId];
        }

        if (!Capsule::schema()->hasTable('tblproducts') || !Capsule::schema()->hasTable('tblproductgroups')) {
            return [];
        }

        try {
            $query = Capsule::table('tblproducts')
                ->join('tblproductgroups', 'tblproducts.gid', '=', 'tblproductgroups.id')
                ->where(function ($q) {
                    $q->where('tblproducts.retired', 0)
                      ->orWhereNull('tblproducts.retired')
                      ->orWhere('tblproducts.retired', '');
                })
                ->where(function ($q) {
                    $q->where('tblproducts.hidden', 0)
                      ->orWhereNull('tblproducts.hidden')
                      ->orWhere('tblproducts.hidden', '');
                })
                ->where(function ($q) {
                    $q->where('tblproductgroups.hidden', 0)
                      ->orWhereNull('tblproductgroups.hidden')
                      ->orWhere('tblproductgroups.hidden', '');
                })
                ->select([
                    'tblproducts.id',
                    'tblproducts.gid',
                    'tblproducts.name',
                    'tblproducts.type',
                    'tblproducts.description',
                    'tblproducts.paytype',
                    'tblproducts.order as prod_order',
                    'tblproductgroups.name as group_name',
                    'tblproductgroups.headline as group_headline',
                    'tblproductgroups.order as group_order',
                ])
                ->orderBy('tblproductgroups.order', 'asc')
                ->orderBy('tblproducts.order', 'asc')
                ->get();

            $products = [];
            $productIds = [];

            foreach ($query as $row) {
                $pid = (int) $row->id;
                $productIds[] = $pid;
                $products[$pid] = [
                    'id'             => $pid,
                    'gid'            => (int) $row->gid,
                    'name'           => (string) $row->name,
                    'type'           => (string) $row->type,
                    'description'    => (string) $row->description,
                    'paytype'        => (string) $row->paytype,
                    'group_name'     => (string) $row->group_name,
                    'group_headline' => (string) ($row->group_headline ?? ''),
                    'pricing'        => [],
                ];
            }

            // Load pricing from tblpricing
            if (!empty($productIds) && Capsule::schema()->hasTable('tblpricing')) {
                $prices = Capsule::table('tblpricing')
                    ->where('type', 'product')
                    ->where('currency', $currencyId)
                    ->whereIn('relid', $productIds)
                    ->get(['relid', 'monthly', 'quarterly', 'semiannually', 'annually', 'biennially']);

                foreach ($prices as $p) {
                    $relId = (int) $p->relid;
                    if (isset($products[$relId])) {
                        $products[$relId]['pricing'] = [
                            'monthly'      => (float) $p->monthly,
                            'quarterly'    => (float) $p->quarterly,
                            'semiannually' => (float) $p->semiannually,
                            'annually'     => (float) $p->annually,
                            'biennially'   => (float) $p->biennially,
                        ];
                    }
                }
            }

            self::$cachedProducts[$currencyId] = $products;
            return $products;
        } catch (\Throwable $e) {
            ModuleLogger::error('catalog_service', 'Error loading active products: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Query active domain pricing from tbldomainpricing & tblpricing
     */
    public static function getActiveDomainPricing(int $currencyId): array
    {
        if (self::$cachedDomainPricing !== null && isset(self::$cachedDomainPricing[$currencyId])) {
            return self::$cachedDomainPricing[$currencyId];
        }

        if (!Capsule::schema()->hasTable('tbldomainpricing')) {
            return [];
        }

        try {
            $tlds = Capsule::table('tbldomainpricing')
                ->orderBy('order', 'asc')
                ->get(); // every column: WHMCS names these dnsmanagement and emailforwarding, and a wrong name emptied the whole list

            $results = [];
            $tldIds = [];
            foreach ($tlds as $t) {
                $tid = (int) $t->id;
                $tldIds[] = $tid;
                $results[$tid] = [
                    'id'           => $tid,
                    'extension'    => (string) $t->extension,
                    'dns'          => !empty($t->dnsmanagement),
                    'email'        => !empty($t->emailforwarding),
                    'idprotection' => !empty($t->idprotection),
                    'price'        => 0.0,
                ];
            }

            // Join with tblpricing for domainregister price (1 year: msetupfee)
            if (!empty($tldIds) && Capsule::schema()->hasTable('tblpricing')) {
                $prices = Capsule::table('tblpricing')
                    ->where('type', 'domainregister')
                    ->where('currency', $currencyId)
                    ->whereIn('relid', $tldIds)
                    ->get(['relid', 'msetupfee']);

                foreach ($prices as $pr) {
                    $rid = (int) $pr->relid;
                    if (isset($results[$rid])) {
                        $results[$rid]['price'] = (float) $pr->msetupfee;
                    }
                }
            }

            $final = array_values($results);
            self::$cachedDomainPricing[$currencyId] = $final;
            return $final;
        } catch (\Throwable $e) {
            ModuleLogger::error('catalog_service', 'Error loading domain pricing: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * What the three domain extras cost a year in one currency (WHMCS: Domain Pricing > Domain Addons, one tblpricing row of
     * type domainaddons). [] when there is no row, so nothing is said about their price.
     */
    private static function domainAddonPrices(int $currencyId): array
    {
        try {
            $row = Capsule::table('tblpricing')->where('type', 'domainaddons')->where('currency', $currencyId)->where('relid', 0)->first();

            return $row ? ['dns' => (float) $row->msetupfee, 'email' => (float) $row->qsetupfee, 'idprotection' => (float) $row->ssetupfee] : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Get active hosting services for a specific client
     */
    private static function getClientActiveServices(int $clientId): array
    {
        if (!Capsule::schema()->hasTable('tblhosting')) {
            return [];
        }

        try {
            return Capsule::table('tblhosting')
                ->where('userid', $clientId)
                ->where('domainstatus', 'Active')
                ->get(['id', 'packageid', 'domain', 'billingcycle'])
                ->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Resolve currency prefix, suffix and ID for client or system default
     */
    private static function resolveCurrency(?int $clientId): array
    {
        $defaultCurrency = ['id' => 1, 'code' => 'USD', 'prefix' => '$', 'suffix' => ''];

        if (!Capsule::schema()->hasTable('tblcurrencies')) {
            return $defaultCurrency;
        }

        try {
            $currencyId = 0;
            if ($clientId && $clientId > 0 && Capsule::schema()->hasTable('tblclients')) {
                $currencyId = (int) Capsule::table('tblclients')->where('id', $clientId)->value('currency');
            }

            if ($currencyId > 0) {
                $cur = Capsule::table('tblcurrencies')->where('id', $currencyId)->first(['id', 'code', 'prefix', 'suffix']);
                if ($cur) {
                    return (array) $cur;
                }
            }

            $def = Capsule::table('tblcurrencies')->where('default', 1)->first(['id', 'code', 'prefix', 'suffix']);
            if ($def) {
                return (array) $def;
            }
        } catch (\Throwable $e) {}

        return $defaultCurrency;
    }

    /**
     * Get system base URL
     */
    private static function getWhmcsSystemUrl(): string
    {
        try {
            if (Capsule::schema()->hasTable('tblconfiguration')) {
                $url = Capsule::table('tblconfiguration')->where('setting', 'SystemURL')->value('value');
                if (!empty($url)) {
                    return rtrim($url, '/');
                }
            }
        } catch (\Throwable $e) {}

        return '';
    }
}
