<?php
/**
 * core/support_guides.php — BJP's own help guides (text only). core/support_articles.php shows them and
 * keeps the copies in the control database up to date on every deploy (supportSyncGuides()).
 *
 * One guide = [category, pages, English title, Swahili title, English steps, Swahili steps
 *              (, Smart POS English steps, Smart POS Swahili steps)]
 *  - pages: help keys (core/help_nav.php). The guide shows only to people who can reach one of them.
 *  - steps: one per line, numbered here. A line that starts with "Tip:" is the tip box.
 *  - {nav:key}  the menu path the reader really sees.   {shop} shop / warehouse wording.
 *  - {ui:Label} a button or field, in the reader's language exactly as on the screen; {ui:A|B} = Smart BMS | shop wording.
 *    tests/test_support_guides_cli.php fails when a label is not on the screens or has no Swahili.
 *  - The last two parts are for Smart POS, where a screen works differently from Smart BMS.
 *
 * Changing a guide: change it here and keep its English title, which is how the copy in the database is found.
 * The copies follow on the next deploy; copies edited in the superadmin are left alone.
 */

if (!function_exists('supportGuideCategories')) {
    /** key => [English, Swahili, icon, order] */
    function supportGuideCategories(): array
    {
        return [
            'start' => ['Getting started', 'Kuanza', 'rocket-takeoff', 10],
            'sell'  => ['Selling', 'Kuuza', 'cart-check', 20],
            'rest'  => ['Restaurant', 'Mgahawa', 'cup-hot', 25],
            'inv'   => ['Quotations, orders & invoices', 'Nukuu, oda na ankara', 'receipt', 28],
            'stock' => ['Products & stock', 'Bidhaa na stoo', 'box', 30],
            'shops' => ['{Shops}', '{Shops}', 'shop', 40],
            'buy'   => ['Buying', 'Manunuzi', 'truck', 45],
            'people'=> ['Customers & suppliers', 'Wateja na wasambazaji', 'people', 50],
            'exp'   => ['Expenses', 'Matumizi', 'cash-stack', 60],
            'money' => ['Money & accounts', 'Fedha na hesabu', 'cash-stack', 62],
            'proj'  => ['Projects, tenders & assets', 'Miradi, zabuni na mali', 'briefcase', 65],
            'hr'    => ['Staff', 'Wafanyakazi', 'person-badge', 67],
            'docs'  => ['Documents & messages', 'Nyaraka na ujumbe', 'file-text', 69],
            'rep'   => ['Reports', 'Ripoti', 'graph-up', 70],
            'set'   => ['Settings & users', 'Mipangilio na watumiaji', 'gear', 80],
        ];
    }
}

if (!function_exists('supportGuideSteps')) {
    /** "a\nb\nTip: c" → "1. a\n2. b\n\nTip: c" */
    function supportGuideSteps(string $s): string
    {
        $n = 0; $out = [];
        foreach (explode("\n", trim($s)) as $l) {
            $l = trim($l);
            $out[] = str_starts_with($l, 'Tip:') ? "\n" . $l : (++$n) . '. ' . $l;
        }
        return implode("\n", $out);
    }
}

if (!function_exists('supportGuides')) {
    /** All guides, steps already numbered: [cat, pages, title_en, title_sw, body_en, body_sw, simple_en, simple_sw] */
    function supportGuides(): array
    {
        static $done = null;
        if ($done !== null) return $done;
        $g = [
            // ── Getting started ─────────────────────────────────────────────
            ['start', [], 'Find your way around', 'Jinsi ya kuzunguka kwenye mfumo',
             "The menu holds every area you can use. It is on the left or across the top; on a phone, tap the menu button.
              Click a menu name to open it, then choose a page. You only see the areas your role allows.
              Your name at the top right holds {ui:My Profile & Settings}, {ui:Help} and {ui:Logout}.
              Tip: An area is missing? Ask your company admin. It may be switched off or not in your role.",
             "Menyu ina sehemu zote unazoweza kutumia. Iko upande wa kushoto au juu; kwenye simu, gusa kitufe cha menyu.
              Bonyeza jina la menyu kuifungua, kisha chagua ukurasa. Unaona sehemu ambazo jukumu lako linaruhusu tu.
              Jina lako juu kulia lina {ui:My Profile & Settings}, {ui:Help} na {ui:Logout}.
              Tip: Kuna sehemu huioni? Muulize msimamizi wa kampuni yako. Huenda imezimwa au haipo kwenye jukumu lako."],
            ['start', ['my_settings'], 'Change your password', 'Badilisha nenosiri lako',
             "Open {nav:my_settings} and choose {ui:Security}.
              Enter your {ui:Current Password}, then the new one twice.
              Choose {ui:Update Password}.
              Tip: Forgot your password? Ask your company admin to set a new one for you.",
             "Fungua {nav:my_settings} kisha chagua {ui:Security}.
              Andika {ui:Current Password}, kisha nenosiri jipya mara mbili.
              Chagua {ui:Update Password}.
              Tip: Umesahau nenosiri? Mwombe msimamizi wa kampuni yako akuwekee jipya."],
            ['start', ['my_settings'], 'Use the system in Swahili or English', 'Tumia mfumo kwa Kiswahili au Kiingereza',
             "Open {nav:my_settings} and choose {ui:Preferences}.
              Choose the {ui:Language}.
              Choose {ui:Save Preferences}.
              Tip: If your company uses one language for everyone, only the admin can change it.",
             "Fungua {nav:my_settings} kisha chagua {ui:Preferences}.
              Chagua {ui:Language}.
              Chagua {ui:Save Preferences}.
              Tip: Kampuni yako ikitumia lugha moja kwa wote, msimamizi pekee ndiye anayeweza kuibadilisha."],

            // ── Selling (POS) ───────────────────────────────────────────────
            ['sell', ['pos'], 'Start and close a shift', 'Fungua na funga zamu',
             "Open {nav:pos} and choose {ui:Start Shift}. Enter the cash in the drawer.
              Sell as usual during the day.
              At the end, choose {ui:End Shift}, count the cash and confirm.
              Tip: Close the shift every day so the cash count stays correct.",
             "Fungua {nav:pos} kisha chagua {ui:Start Shift}. Andika fedha zilizopo kwenye droo.
              Uza kama kawaida siku nzima.
              Mwisho wa siku, chagua {ui:End Shift}, hesabu fedha na uthibitishe.
              Tip: Funga zamu kila siku ili hesabu ya fedha ibaki sahihi."],
            ['sell', ['pos'], 'Sell items and give a receipt', 'Uza bidhaa na toa risiti',
             "Open {nav:pos}.
              Click products to add them, or search by name or barcode.
              Choose the {ui:Payment Method} and enter the {ui:Amount Tendered}.
              Choose {ui:PROCESS PAYMENT}, then print the receipt.",
             "Fungua {nav:pos}.
              Bonyeza bidhaa kuziongeza, au tafuta kwa jina au msimbopau.
              Chagua {ui:Payment Method} na andika {ui:Amount Tendered}.
              Chagua {ui:PROCESS PAYMENT}, kisha chapisha risiti."],
            ['sell', ['pos'], 'Sell on credit (on account)', 'Uza kwa mkopo',
             "In {nav:pos}, add the items and choose the customer.
              Under {ui:Payment Method}, choose {ui:Customer Credit}.
              Enter the {ui:Amount paid now}, or leave 0 if everything is on credit.
              Choose {ui:PROCESS PAYMENT}. The rest is added to what the customer owes.
              Tip: The customer must exist first. Add them in {nav:customers}.",
             "Kwenye {nav:pos}, ongeza bidhaa na chagua mteja.
              Kwenye {ui:Payment Method}, chagua {ui:Customer Credit}.
              Andika {ui:Amount paid now}, au acha 0 kama yote ni mkopo.
              Chagua {ui:PROCESS PAYMENT}. Kilichobaki kinaongezwa kwenye deni la mteja.
              Tip: Mteja lazima awe amesajiliwa kwanza. Mwongeze kwenye {nav:customers}."],
            ['sell', ['pos'], 'Return an item a customer brought back', 'Pokea bidhaa iliyorudishwa na mteja',
             "In {nav:pos}, choose {ui:Workspace|Sales Overview}.
              In {ui:Sales History}, find the receipt and choose {ui:Return / Refund} from its actions.
              Enter the quantity coming back and the reason, then choose {ui:Process Return}.
              Tip: Returned stock goes back to the {shop} it was sold from. If the customer still owes on that sale, the return comes off the debt first.",
             "Kwenye {nav:pos}, chagua {ui:Workspace|Sales Overview}.
              Kwenye {ui:Sales History}, tafuta risiti kisha chagua {ui:Return / Refund} kwenye vitendo vyake.
              Andika idadi inayorudishwa na sababu, kisha chagua {ui:Process Return}.
              Tip: Bidhaa iliyorudishwa inarudi kwenye {shop} ilikouzwa. Kama mteja bado anadaiwa kwenye mauzo hayo, marejesho yanapunguza deni kwanza."],
            ['sell', ['pos'], 'Hold a sale and finish it later', 'Weka mauzo pembeni na uyamalize baadaye',
             "In {nav:pos}, add the items as usual.
              Choose the pause button ({ui:Hold Sale}). The sale is saved and the screen is free.
              To finish, choose the list button ({ui:View Held Sales}), open the sale and take the payment.",
             "Kwenye {nav:pos}, ongeza bidhaa kama kawaida.
              Chagua kitufe cha kusimamisha ({ui:Hold Sale}). Mauzo yanahifadhiwa na ukurasa unakuwa tupu.
              Kumalizia, chagua kitufe cha orodha ({ui:View Held Sales}), fungua mauzo hayo na upokee malipo.",
             "In {nav:pos}, add the items as usual.
              Choose {ui:Hold}. The sale is saved and the screen is free.
              To finish, choose {ui:Held}, open the sale and take the payment.",
             "Kwenye {nav:pos}, ongeza bidhaa kama kawaida.
              Chagua {ui:Hold}. Mauzo yanahifadhiwa na ukurasa unakuwa tupu.
              Kumalizia, chagua {ui:Held}, fungua mauzo hayo na upokee malipo."],
            ['sell', ['pos'], 'Record a sale you forgot to enter', 'Rekodi mauzo uliyosahau kuingiza',
             "In {nav:pos}, choose {ui:Record Old Sale}.
              Choose the day and time of the sale, then {ui:Start recording}.
              Enter the sale as usual and take the payment.
              Go back to today's sales when you finish.",
             "Kwenye {nav:pos}, chagua {ui:Record Old Sale}.
              Chagua siku na saa ya mauzo hayo, kisha {ui:Start recording}.
              Ingiza mauzo kama kawaida na upokee malipo.
              Ukimaliza, rudi kwenye mauzo ya leo."],

            // ── Quotations, orders & invoices (Smart BMS) ───────────────────
            ['inv', ['invoices'], 'Send an invoice to a customer', 'Tuma ankara kwa mteja',
             "Open {nav:invoices} and choose {ui:New Invoice}.
              Choose the customer, dates and {shop}, then use {ui:Add Item} for each line.
              Choose {ui:Create Invoice}.
              Open the invoice, choose {ui:Mark Reviewed}, then {ui:Approve}.
              Choose {ui:Print Invoice} to print it or save it as PDF for the customer.
              Tip: Selling only services? Tick {ui:Service Invoice (Non-Inventory)}, so no {shop} is needed.",
             "Fungua {nav:invoices} kisha chagua {ui:New Invoice}.
              Chagua mteja, tarehe na {shop}, kisha tumia {ui:Add Item} kwa kila mstari.
              Chagua {ui:Create Invoice}.
              Fungua ankara hiyo, chagua {ui:Mark Reviewed}, kisha {ui:Approve}.
              Chagua {ui:Print Invoice} kuichapisha au kuihifadhi kama PDF ya mteja.
              Tip: Unauza huduma tu? Weka alama kwenye {ui:Service Invoice (Non-Inventory)}, ili usihitaji {shop}."],
            ['inv', ['invoices'], 'Record a payment on an invoice', 'Rekodi malipo ya ankara',
             "Open {nav:invoices} and open the invoice. It must be approved.
              Choose {ui:Record Payment}.
              Enter the {ui:Amount}, the {ui:Payment Method} and the account that received the money.
              Choose {ui:Save Payment}. What is left stays as the balance.",
             "Fungua {nav:invoices} kisha fungua ankara. Lazima iwe imeidhinishwa.
              Chagua {ui:Record Payment}.
              Andika {ui:Amount}, {ui:Payment Method} na akaunti iliyopokea fedha.
              Chagua {ui:Save Payment}. Kilichobaki kinabaki kama deni."],
            ['inv', ['receive_payment'], 'Receive one payment for several invoices', 'Pokea malipo moja kwa ankara kadhaa',
             "Open {nav:receive_payment}, choose the customer and choose {ui:Filter}.
              Enter the {ui:Amount Received} and the account it was {ui:Received Into}.
              Choose {ui:Auto-apply (oldest first)}, or type the amount next to each invoice.
              Choose {ui:Save Receipt}.
              Tip: Paid before any invoice? Choose {ui:Customer Deposits}, then {ui:Record Advance}.",
             "Fungua {nav:receive_payment}, chagua mteja kisha chagua {ui:Filter}.
              Andika {ui:Amount Received} na akaunti kwenye {ui:Received Into}.
              Chagua {ui:Auto-apply (oldest first)}, au andika kiasi kwenye kila ankara.
              Chagua {ui:Save Receipt}.
              Tip: Amelipa kabla ya ankara? Chagua {ui:Customer Deposits}, kisha {ui:Record Advance}."],
            ['inv', ['quotations'], 'Make a quotation', 'Tengeneza nukuu ya bei',
             "Open {nav:quotations} and choose {ui:New Quotation}.
              Choose the customer, then use {ui:Add Item} for each product or service.
              Choose {ui:Save Quotation}.
              Open it, choose {ui:Mark as Reviewed}, then {ui:Approve}, and print it for the customer.
              When the customer agrees, choose {ui:Convert to Order}.",
             "Fungua {nav:quotations} kisha chagua {ui:New Quotation}.
              Chagua mteja, kisha tumia {ui:Add Item} kwa kila bidhaa au huduma.
              Chagua {ui:Save Quotation}.
              Ifungue, chagua {ui:Mark as Reviewed}, kisha {ui:Approve}, na uichapishe kwa mteja.
              Mteja akikubali, chagua {ui:Convert to Order}."],
            ['inv', ['sales_orders'], 'Make a sales order', 'Tengeneza oda ya mauzo',
             "Open {nav:sales_orders} and choose {ui:New Sales Order}.
              Choose the customer, add the items and choose {ui:Create Order}.
              Open the order, choose {ui:Mark Reviewed}, then {ui:Approve Order}.
              From the approved order, choose {ui:Create Delivery Note} or {ui:Create Invoice}.",
             "Fungua {nav:sales_orders} kisha chagua {ui:New Sales Order}.
              Chagua mteja, ongeza bidhaa kisha chagua {ui:Create Order}.
              Fungua oda, chagua {ui:Mark Reviewed}, kisha {ui:Approve Order}.
              Kwenye oda iliyoidhinishwa, chagua {ui:Create Delivery Note} au {ui:Create Invoice}."],
            ['inv', ['lpo'], 'Record a purchase order (LPO) from a customer', 'Rekodi LPO kutoka kwa mteja',
             "Open {nav:lpo} and choose {ui:New LPO}.
              Choose the customer, the dates and the items they ordered. Attach their document.
              Choose {ui:Create LPO}.
              Open it, choose {ui:Mark Reviewed}, then {ui:Approve LPO}.",
             "Fungua {nav:lpo} kisha chagua {ui:New LPO}.
              Chagua mteja, tarehe na bidhaa alizoagiza. Ambatisha hati yake.
              Chagua {ui:Create LPO}.
              Ifungue, chagua {ui:Mark Reviewed}, kisha {ui:Approve LPO}."],
            ['inv', ['dn'], 'Deliver goods with a delivery note', 'Peleka bidhaa kwa hati ya kukabidhi (DN)',
             "Open {nav:dn} and choose {ui:Create DN}.
              Choose the customer, and the sales order or LPO if there is one.
              Add the items, attach the reference document and choose {ui:Create Delivery Note}.
              Open it, choose {ui:Mark Reviewed}, then {ui:Approve DN}, and print it to go with the goods.
              Choose {ui:Create Invoice} on it when you are ready to bill.",
             "Fungua {nav:dn} kisha chagua {ui:Create DN}.
              Chagua mteja, pamoja na oda ya mauzo au LPO kama ipo.
              Ongeza bidhaa, ambatisha hati ya rejea kisha chagua {ui:Create Delivery Note}.
              Ifungue, chagua {ui:Mark Reviewed}, kisha {ui:Approve DN}, na uichapishe iende na bidhaa.
              Ukiwa tayari kutoza, chagua {ui:Create Invoice} kwenye hati hiyo."],
            ['inv', ['sales_returns'], 'Take back goods from a customer', 'Pokea bidhaa zinazorudishwa na mteja',
             "Open {nav:sales_returns} and choose {ui:New Return}.
              Search the sales order, choose {ui:Load Items} and enter what is coming back.
              Choose {ui:Submit Return}.
              Open the return, choose {ui:Send for Review}, then {ui:Approve}.
              Choose {ui:Create Credit Note} on it to give the customer their money back.",
             "Fungua {nav:sales_returns} kisha chagua {ui:New Return}.
              Tafuta oda ya mauzo, chagua {ui:Load Items} na andika kinachorudishwa.
              Chagua {ui:Submit Return}.
              Fungua marejesho hayo, chagua {ui:Send for Review}, kisha {ui:Approve}.
              Chagua {ui:Create Credit Note} ili kumrudishia mteja fedha zake."],
            ['inv', ['credit_notes'], 'Refund a customer with a credit note', 'Mrudishie mteja fedha kwa hati ya kupunguza deni',
             "Open {nav:credit_notes} and choose {ui:New Credit Note}.
              Choose the customer and the {ui:Approved Sales Return}, check the lines and choose {ui:Create Credit Note}.
              Open it, choose {ui:Send for Review}, then {ui:Approve}.
              When you pay the money back, choose {ui:Record Payment}, then {ui:Pay & Mark Refunded}.",
             "Fungua {nav:credit_notes} kisha chagua {ui:New Credit Note}.
              Chagua mteja na {ui:Approved Sales Return}, kagua mistari kisha chagua {ui:Create Credit Note}.
              Ifungue, chagua {ui:Send for Review}, kisha {ui:Approve}.
              Unaporudisha fedha, chagua {ui:Record Payment}, kisha {ui:Pay & Mark Refunded}."],

            // ── Products & stock ────────────────────────────────────────────
            ['stock', ['products'], 'Add a product', 'Ongeza bidhaa',
             "Open {nav:products} and choose {ui:Add New Product}.
              Fill in {ui:Basic Info}, {ui:Pricing} and {ui:Inventory}. Fields with a red star are required.
              Choose {ui:Create Product}. It can now be used in quotations, orders, invoices and purchases.",
             "Fungua {nav:products} kisha chagua {ui:Add New Product}.
              Jaza {ui:Basic Info}, {ui:Pricing} na {ui:Inventory}. Sehemu zenye nyota nyekundu ni za lazima.
              Chagua {ui:Create Product}. Sasa inaweza kutumika kwenye nukuu, oda, ankara na manunuzi.",
             "Open {nav:products} and choose {ui:Add New Product}.
              Enter the name, buying price and selling price.
              Choose {ui:Create Product}. It can now be sold in {nav:pos}.",
             "Fungua {nav:products} kisha chagua {ui:Add New Product}.
              Andika jina, bei ya kununua na bei ya kuuza.
              Chagua {ui:Create Product}. Sasa inaweza kuuzwa kwenye {nav:pos}."],
            ['stock', ['services'], 'Add a service you sell', 'Ongeza huduma unayouza',
             "Open {nav:services} and choose {ui:Add New}.
              Enter the name and the selling price.
              Choose {ui:Create Product}. A service has no stock to count.",
             "Fungua {nav:services} kisha chagua {ui:Add New}.
              Andika jina na bei ya kuuza.
              Chagua {ui:Create Product}. Huduma haina stoo ya kuhesabu."],
            ['stock', ['categories'], 'Group products into categories', 'Panga bidhaa kwa makundi',
             "Open {nav:categories} and choose {ui:New Category}.
              Enter the {ui:Category Name}. Choose a {ui:Parent Category} if it belongs under another one.
              Choose {ui:Save Category}, then choose it when you add or edit a product.",
             "Fungua {nav:categories} kisha chagua {ui:New Category}.
              Andika {ui:Category Name}. Chagua {ui:Parent Category} kama liko chini ya kundi lingine.
              Chagua {ui:Save Category}, kisha litumie unapoongeza au kuhariri bidhaa."],
            ['stock', ['stock_adjustments'], 'Correct the stock count', 'Sahihisha idadi ya stoo',
             "Open {nav:stock_adjustments} and choose {ui:New Adjustment}.
              Choose the {shop} and the product. The {ui:Current Stock} is shown.
              Choose the {ui:Adjustment Type}, enter the {ui:Quantity} and the {ui:Reason}.
              Choose {ui:Save Adjustment}. The stock changes immediately.",
             "Fungua {nav:stock_adjustments} kisha chagua {ui:New Adjustment}.
              Chagua {shop} na bidhaa. {ui:Current Stock} inaonyeshwa.
              Chagua {ui:Adjustment Type}, andika {ui:Quantity} na {ui:Reason}.
              Chagua {ui:Save Adjustment}. Stoo inabadilika mara moja."],
            ['stock', ['inventory_valuation'], 'See what your stock is worth', 'Ona thamani ya stoo yako',
             "Open {nav:inventory_valuation}.
              Choose the {ui:Category} and the {ui:As of Date} if you need them, then {ui:Apply Filters}.
              Read the total value, or choose {ui:Excel} or {ui:Print}.",
             "Fungua {nav:inventory_valuation}.
              Chagua {ui:Category} na {ui:As of Date} ukihitaji, kisha {ui:Apply Filters}.
              Soma jumla ya thamani, au chagua {ui:Excel} au {ui:Print}."],
            ['stock', ['restock'], 'Receive new stock', 'Pokea bidhaa mpya',
             "Open {nav:restock}.
              Choose the product, enter the {ui:Quantity} and choose the {shop}.
              Check the {ui:Buying Price} and {ui:Retail Price}, and choose the account you {ui:Paid From}.
              Choose {ui:Save Restock}. The stock goes up immediately.",
             "Fungua {nav:restock}.
              Chagua bidhaa, andika {ui:Quantity} na chagua {shop}.
              Kagua {ui:Buying Price} na {ui:Retail Price}, kisha chagua akaunti kwenye {ui:Paid From}.
              Chagua {ui:Save Restock}. Stoo inaongezeka mara moja."],

            // ── Shops / warehouses ──────────────────────────────────────────
            ['shops', ['warehouses'], 'Add a new {shop}', 'Ongeza {shop} jipya',
             "Open {nav:warehouses} and choose {ui:Add New Warehouse|Add New Shop}.
              Enter the name and where it is.
              Choose {ui:Save Warehouse|Save Shop}. You can now keep stock there.
              Tip: Your plan may limit how many you can have.",
             "Fungua {nav:warehouses} kisha chagua {ui:Add New Warehouse|Add New Shop}.
              Andika jina na mahali lilipo.
              Chagua {ui:Save Warehouse|Save Shop}. Sasa unaweza kuweka bidhaa hapo.
              Tip: Mpango wako unaweza kuwa na ukomo wa idadi."],
            ['shops', ['warehouses'], 'Move stock between {shops}', 'Hamisha bidhaa kati ya {shops}',
             "Open {nav:warehouses} and choose {ui:Transfer Stock} from the actions of the one sending.
              On the transfers page, choose {ui:New Transfer}.
              Choose the {ui:Source}, the {ui:Destination}, the products and the quantities.
              Choose {ui:Complete Transfer}.",
             "Fungua {nav:warehouses} kisha chagua {ui:Transfer Stock} kwenye vitendo vya {shop} linalotoa.
              Kwenye ukurasa wa uhamisho, chagua {ui:New Transfer}.
              Chagua {ui:Source}, {ui:Destination}, bidhaa na idadi.
              Chagua {ui:Complete Transfer}."],

            // ── Buying (Smart BMS) ──────────────────────────────────────────
            ['buy', ['purchase_orders'], 'Make a purchase order', 'Tengeneza oda ya manunuzi',
             "Open {nav:purchase_orders} and choose {ui:New Order}.
              Choose the supplier and add the items, quantities and prices.
              Choose {ui:Create Purchase Order}.
              Open it, choose {ui:Mark Reviewed}, then {ui:Approve Order}, and print it for the supplier.",
             "Fungua {nav:purchase_orders} kisha chagua {ui:New Order}.
              Chagua msambazaji na ongeza bidhaa, idadi na bei.
              Chagua {ui:Create Purchase Order}.
              Ifungue, chagua {ui:Mark Reviewed}, kisha {ui:Approve Order}, na uichapishe kwa msambazaji."],
            ['buy', ['rfq'], 'Ask a supplier for prices (RFQ)', 'Omba bei kwa msambazaji (RFQ)',
             "Open {nav:rfq} and choose {ui:Create RFQ}.
              Choose the supplier and add the items you need.
              Choose {ui:Submit RFQ}.
              Open it, choose {ui:Review}, then {ui:Approve}, and print it for the supplier.
              When you agree on prices, choose {ui:Create PO} on it.",
             "Fungua {nav:rfq} kisha chagua {ui:Create RFQ}.
              Chagua msambazaji na ongeza bidhaa unazohitaji.
              Chagua {ui:Submit RFQ}.
              Ifungue, chagua {ui:Review}, kisha {ui:Approve}, na uichapishe kwa msambazaji.
              Mkikubaliana bei, chagua {ui:Create PO} kwenye ombi hilo."],
            ['buy', ['grn'], 'Receive goods from a supplier (GRN)', 'Pokea bidhaa kutoka kwa msambazaji (GRN)',
             "Open {nav:grn} and choose {ui:New GRN}.
              Choose the supplier, and the purchase order or delivery note if there is one.
              Check the quantities you really received and save.
              Open it, choose {ui:Mark Reviewed}, then {ui:Approve GRN}. The stock goes up when it is approved.",
             "Fungua {nav:grn} kisha chagua {ui:New GRN}.
              Chagua msambazaji, pamoja na oda ya ununuzi au hati ya kukabidhi kama ipo.
              Kagua idadi uliyopokea kweli kisha hifadhi.
              Ifungue, chagua {ui:Mark Reviewed}, kisha {ui:Approve GRN}. Stoo inaongezeka ikiidhinishwa."],
            ['buy', ['received_invoices'], 'Record and pay a supplier bill', 'Rekodi na lipa ankara ya msambazaji',
             "Open {nav:received_invoices} and choose {ui:Record Invoice}.
              Choose the supplier, enter their invoice number and dates, and add the items.
              Choose {ui:Save Invoice}.
              From the actions of the bill, choose {ui:Mark Reviewed}, then {ui:Approve}.
              To pay, choose {ui:Record Payment}, enter the amount and the account, then {ui:Confirm Payment}.
              Tip: Paying a sub-contractor? Choose {ui:Sub-Contractor} at the top of the form.",
             "Fungua {nav:received_invoices} kisha chagua {ui:Record Invoice}.
              Chagua msambazaji, andika namba ya ankara yake na tarehe, kisha ongeza bidhaa.
              Chagua {ui:Save Invoice}.
              Kwenye vitendo vya ankara hiyo, chagua {ui:Mark Reviewed}, kisha {ui:Approve}.
              Kulipa, chagua {ui:Record Payment}, andika kiasi na akaunti, kisha {ui:Confirm Payment}.
              Tip: Unamlipa mkandarasi mdogo? Chagua {ui:Sub-Contractor} juu ya fomu."],
            ['buy', ['purchase_returns'], 'Return goods to a supplier', 'Rudisha bidhaa kwa msambazaji',
             "Open {nav:purchase_returns} and choose {ui:New Return}.
              Choose the supplier and the reason, then add the items going back.
              Choose {ui:Create Return}.
              Open it, choose {ui:Send for Review}, then {ui:Approve}. The stock goes down when it is approved.
              Choose {ui:Create Debit Note} on it to claim the money.",
             "Fungua {nav:purchase_returns} kisha chagua {ui:New Return}.
              Chagua msambazaji na sababu, kisha ongeza bidhaa zinazorudishwa.
              Chagua {ui:Create Return}.
              Ifungue, chagua {ui:Send for Review}, kisha {ui:Approve}. Stoo inapungua ikiidhinishwa.
              Chagua {ui:Create Debit Note} ili kudai fedha."],
            ['buy', ['debit_notes'], 'Claim money back from a supplier', 'Dai fedha kutoka kwa msambazaji',
             "Open {nav:debit_notes} and choose {ui:New Debit Note}.
              Choose the supplier and the {ui:Approved Purchase Return}, check the lines and choose {ui:Create Debit Note}.
              Open it, choose {ui:Send for Review}, then {ui:Approve}.
              When the supplier pays you back, choose {ui:Record Refund}, then {ui:Record & Mark Paid}.",
             "Fungua {nav:debit_notes} kisha chagua {ui:New Debit Note}.
              Chagua msambazaji na {ui:Approved Purchase Return}, kagua mistari kisha chagua {ui:Create Debit Note}.
              Ifungue, chagua {ui:Send for Review}, kisha {ui:Approve}.
              Msambazaji akirudisha fedha, chagua {ui:Record Refund}, kisha {ui:Record & Mark Paid}."],

            // ── Customers & suppliers ───────────────────────────────────────
            ['people', ['customers'], 'Add a customer', 'Ongeza mteja',
             "Open {nav:customers} and choose {ui:Add New Customer}.
              Fill in {ui:Basic Info} and {ui:Contact Details}. The TIN, credit limit and payment terms are under {ui:Financial}.
              Choose {ui:Save Customer}.
              Tip: Many customers? Choose {ui:Import} and use the template.",
             "Fungua {nav:customers} kisha chagua {ui:Add New Customer}.
              Jaza {ui:Basic Info} na {ui:Contact Details}. TIN, ukomo wa mkopo na masharti ya malipo yako kwenye {ui:Financial}.
              Chagua {ui:Save Customer}.
              Tip: Una wateja wengi? Chagua {ui:Import} na utumie kiolezo.",
             "Open {nav:customers} and choose {ui:Add New Customer}.
              Enter the name and phone number.
              Choose {ui:Save Customer}. You can now choose this customer when you sell.",
             "Fungua {nav:customers} kisha chagua {ui:Add New Customer}.
              Andika jina na namba ya simu.
              Chagua {ui:Save Customer}. Sasa unaweza kumchagua mteja huyu unapouza."],
            ['people', ['suppliers'], 'Add a supplier', 'Ongeza msambazaji',
             "Open {nav:suppliers} and choose {ui:Add New Supplier}.
              Fill in {ui:Basic Info} and {ui:Contact Details}. The TIN and bank account are under {ui:Financial}.
              Choose {ui:Save Supplier}.",
             "Fungua {nav:suppliers} kisha chagua {ui:Add New Supplier}.
              Jaza {ui:Basic Info} na {ui:Contact Details}. TIN na akaunti ya benki ziko kwenye {ui:Financial}.
              Chagua {ui:Save Supplier}.",
             "Open {nav:suppliers} and choose {ui:Add New Supplier}.
              Enter the name and phone number.
              Choose {ui:Save Supplier}.",
             "Fungua {nav:suppliers} kisha chagua {ui:Add New Supplier}.
              Andika jina na namba ya simu.
              Chagua {ui:Save Supplier}."],
            ['people', ['sub_contractors'], 'Add a sub-contractor', 'Ongeza mkandarasi mdogo',
             "Open {nav:sub_contractors} and choose {ui:Add Sub-Contractor}.
              Fill in {ui:Basic Info} and {ui:Contact Details}, and link the project if there is one.
              Choose {ui:Save Sub-Contractor}.
              Tip: Record what they charge you in {nav:received_invoices}.",
             "Fungua {nav:sub_contractors} kisha chagua {ui:Add Sub-Contractor}.
              Jaza {ui:Basic Info} na {ui:Contact Details}, na unganisha mradi kama upo.
              Chagua {ui:Save Sub-Contractor}.
              Tip: Rekodi anachokudai kwenye {nav:received_invoices}."],
            ['people', ['crm_leads'], 'Follow up a possible customer (lead)', 'Fuatilia mteja mtarajiwa',
             "Open {nav:crm_leads} and choose {ui:Add Lead}.
              Enter the name, phone, {ui:Pipeline Stage} and expected value, then choose {ui:Save Lead}.
              Open the lead and choose {ui:Log Activity} after every call or meeting.
              When they buy, choose {ui:Convert Lead}.",
             "Fungua {nav:crm_leads} kisha chagua {ui:Add Lead}.
              Andika jina, simu, {ui:Pipeline Stage} na thamani inayotarajiwa, kisha chagua {ui:Save Lead}.
              Fungua mteja huyo na chagua {ui:Log Activity} baada ya kila simu au mkutano.
              Akinunua, chagua {ui:Convert Lead}."],
            ['people', ['field_visits'], 'Record a customer visit', 'Rekodi ziara kwa mteja',
             "Open {nav:field_visits} and choose {ui:Record a visit}.
              Enter the client, their business and the place you visited.
              Choose how they responded, and a follow-up date if you will go back.
              Choose {ui:Save}. Visits to repeat show under {ui:To follow up}.",
             "Fungua {nav:field_visits} kisha chagua {ui:Record a visit}.
              Andika jina la mteja, biashara yake na mahali ulipotembelea.
              Chagua alivyojibu, na tarehe ya kufuatilia kama utarudi.
              Chagua {ui:Save}. Ziara za kurudia zinaonekana kwenye {ui:To follow up}."],

            // ── Expenses ────────────────────────────────────────────────────
            ['exp', ['expenses'], 'Record a business expense', 'Rekodi matumizi ya biashara',
             "Open {nav:expenses} and choose {ui:Add New Expense}.
              Choose the date, {ui:Expense Type}, {ui:Expense Category} and who was paid.
              Enter the {ui:Amount}, the account in {ui:Paid From} and a description, then choose {ui:Save Expense}.
              Open the expense and choose {ui:Mark as Reviewed}, then {ui:Approve Expense}.
              Once the money is out, choose {ui:Mark as Paid}.
              Tip: It is counted in your reports once it is approved.",
             "Fungua {nav:expenses} kisha chagua {ui:Add New Expense}.
              Chagua tarehe, {ui:Expense Type}, {ui:Expense Category} na aliyelipwa.
              Andika {ui:Amount}, akaunti kwenye {ui:Paid From} na maelezo, kisha chagua {ui:Save Expense}.
              Fungua tumizi hilo na chagua {ui:Mark as Reviewed}, kisha {ui:Approve Expense}.
              Fedha zikitoka, chagua {ui:Mark as Paid}.
              Tip: Linahesabiwa kwenye ripoti likishaidhinishwa.",
             "Open {nav:expenses} and choose {ui:Add New Expense}.
              Choose what it was for, enter the {ui:Amount} and who was paid.
              Choose {ui:Save Expense}. It counts straight away.",
             "Fungua {nav:expenses} kisha chagua {ui:Add New Expense}.
              Chagua yalikuwa ya nini, andika {ui:Amount} na aliyelipwa.
              Chagua {ui:Save Expense}. Yanahesabiwa mara moja."],

            // ── Money & accounts (Smart BMS) ────────────────────────────────
            ['money', ['payment_vouchers'], 'Make and pay a payment voucher', 'Andaa na lipa hati ya malipo',
             "Open {nav:payment_vouchers} and choose {ui:New Voucher}.
              Enter the amount, who is paid and what for, then choose {ui:Save Voucher}.
              From its actions, choose {ui:Mark as Reviewed}, then {ui:Approve}.
              Choose {ui:Pay Voucher}, choose the account and choose {ui:Record Payment}.",
             "Fungua {nav:payment_vouchers} kisha chagua {ui:New Voucher}.
              Andika kiasi, anayelipwa na sababu, kisha chagua {ui:Save Voucher}.
              Kwenye vitendo vyake, chagua {ui:Mark as Reviewed}, kisha {ui:Approve}.
              Chagua {ui:Pay Voucher}, chagua akaunti kisha chagua {ui:Record Payment}."],
            ['money', ['revenue'], 'Record other income', 'Rekodi mapato mengine',
             "Open {nav:revenue} and choose {ui:New Revenue}.
              Choose the {ui:Income Account}, the account it was {ui:Received Into} and the amount.
              Choose {ui:Create Revenue}.
              From its actions, choose {ui:Mark Reviewed}, then {ui:Approve}.",
             "Fungua {nav:revenue} kisha chagua {ui:New Revenue}.
              Chagua {ui:Income Account}, akaunti kwenye {ui:Received Into} na kiasi.
              Chagua {ui:Create Revenue}.
              Kwenye vitendo vyake, chagua {ui:Mark Reviewed}, kisha {ui:Approve}."],
            ['money', ['budget'], 'Set a budget and follow it', 'Weka bajeti na uifuatilie',
             "Open {nav:budget} and choose {ui:Add Budget}.
              Choose the year and month, name it, and use {ui:Add Item Manually} for each line.
              Choose {ui:Save Budget}, then {ui:Approve} it from its actions.
              The page compares the budget with what was really spent.",
             "Fungua {nav:budget} kisha chagua {ui:Add Budget}.
              Chagua mwaka na mwezi, ipe jina, na tumia {ui:Add Item Manually} kwa kila mstari.
              Chagua {ui:Save Budget}, kisha {ui:Approve} kwenye vitendo vyake.
              Ukurasa unalinganisha bajeti na matumizi halisi."],
            ['money', ['bank_accounts'], 'Add a bank, cash or mobile money account', 'Ongeza akaunti ya benki, fedha taslimu au simu',
             "Open {nav:bank_accounts} and choose {ui:Add Bank Account}.
              Enter the code and name, choose the {ui:Account Type} and the {ui:Opening Balance}.
              Choose {ui:Create Account}. You can now pay from it and receive into it.",
             "Fungua {nav:bank_accounts} kisha chagua {ui:Add Bank Account}.
              Andika namba na jina, chagua {ui:Account Type} na {ui:Opening Balance}.
              Chagua {ui:Create Account}. Sasa unaweza kulipa na kupokea kupitia akaunti hiyo."],
            ['money', ['bank_transfers'], 'Move money between your accounts', 'Hamisha fedha kati ya akaunti zako',
             "Open {nav:bank_transfers} and choose {ui:New Transfer}.
              Choose the {ui:From Account} and the {ui:To Account}, and enter the amount and any charges.
              Choose {ui:Create Transfer}.",
             "Fungua {nav:bank_transfers} kisha chagua {ui:New Transfer}.
              Chagua {ui:From Account} na {ui:To Account}, andika kiasi na makato kama yapo.
              Chagua {ui:Create Transfer}."],
            ['money', ['bank_reconciliation'], 'Check your books against the bank statement', 'Linganisha hesabu zako na taarifa ya benki',
             "Open {nav:bank_reconciliation} and choose {ui:New Reconciliation}.
              Choose the account and period, enter the {ui:Statement Balance} and choose {ui:Create Reconciliation}.
              Open it and match each line. {ui:Suggest Matches} does the easy ones.
              When the difference is zero, choose {ui:Finalize Reconciliation}.",
             "Fungua {nav:bank_reconciliation} kisha chagua {ui:New Reconciliation}.
              Chagua akaunti na kipindi, andika {ui:Statement Balance} kisha chagua {ui:Create Reconciliation}.
              Ifungue na ulinganishe kila mstari. {ui:Suggest Matches} inasaidia kupata zilizo wazi.
              Tofauti ikiwa sifuri, chagua {ui:Finalize Reconciliation}."],
            ['money', ['petty_cash'], 'Use petty cash', 'Tumia fedha za matumizi madogo',
             "Open {nav:petty_cash}.
              To put money in, choose {ui:Top Up (Deposit)}, choose the account it comes from and choose {ui:Save Deposit}.
              To spend, choose {ui:Record Expense}, enter the amount, who received it and why.
              Choose {ui:Save Expense}. The balance goes down.",
             "Fungua {nav:petty_cash}.
              Kuweka fedha, chagua {ui:Top Up (Deposit)}, chagua akaunti zinakotoka kisha chagua {ui:Save Deposit}.
              Kutumia, chagua {ui:Record Expense}, andika kiasi, aliyepokea na sababu.
              Chagua {ui:Save Expense}. Salio linapungua."],
            ['money', ['cash_register'], 'Open and close the cash register', 'Fungua na funga sanduku la fedha',
             "Open {nav:cash_register} and choose {ui:Open Shift}.
              Enter the opening cash and choose {ui:Start Shift}.
              At the end, choose {ui:Close Shift}, enter the cash you counted and choose {ui:Reconcile & Close}.",
             "Fungua {nav:cash_register} kisha chagua {ui:Open Shift}.
              Andika fedha za kuanzia kisha chagua {ui:Start Shift}.
              Mwisho, chagua {ui:Close Shift}, andika fedha ulizohesabu kisha chagua {ui:Reconcile & Close}."],
            ['money', ['chart_of_accounts'], 'Add an account to the chart of accounts', 'Ongeza akaunti kwenye chati ya akaunti',
             "Open {nav:chart_of_accounts} and choose {ui:Add Account}.
              Enter the code and name, and choose the type and the parent account.
              Choose {ui:Save Account}.
              Tip: Not sure which type? Ask your accountant first; it decides which report it shows in.",
             "Fungua {nav:chart_of_accounts} kisha chagua {ui:Add Account}.
              Andika namba na jina, chagua aina na akaunti kuu.
              Chagua {ui:Save Account}.
              Tip: Huna uhakika na aina? Muulize mhasibu wako kwanza; ndiyo inaamua ripoti inayoonyesha."],
            ['money', ['journals'], 'Record a journal entry', 'Rekodi ingizo la jarida',
             "Open {nav:journals} and choose {ui:New Compound Entry}.
              Enter the date and description.
              Use {ui:Add Debit} and {ui:Add Credit} for each account. The two totals must be equal.
              Choose {ui:Save Journal Entry}.
              Tip: Use this only for corrections. Sales, bills and expenses post by themselves.",
             "Fungua {nav:journals} kisha chagua {ui:New Compound Entry}.
              Andika tarehe na maelezo.
              Tumia {ui:Add Debit} na {ui:Add Credit} kwa kila akaunti. Jumla mbili lazima zilingane.
              Chagua {ui:Save Journal Entry}.
              Tip: Tumia hii kwa masahihisho tu. Mauzo, ankara na matumizi yanajiingiza yenyewe."],

            // ── Projects, tenders & assets (Smart BMS) ──────────────────────
            ['proj', ['projects'], 'Create a project', 'Anzisha mradi',
             "Open {nav:projects} and choose {ui:New Project}.
              Fill in the name, client, contract details, start date and duration, and attach the contract.
              Choose {ui:Save Project}.
              Choose this project on expenses, orders, bills and invoices to follow its costs.",
             "Fungua {nav:projects} kisha chagua {ui:New Project}.
              Jaza jina, mteja, taarifa za mkataba, tarehe ya kuanza na muda, na ambatisha mkataba.
              Chagua {ui:Save Project}.
              Chagua mradi huu kwenye matumizi, oda na ankara ili kufuatilia gharama zake."],
            ['proj', ['projects'], 'See how much a project has spent', 'Ona mradi umetumia kiasi gani',
             "When you record an expense or a bill, choose the project in the {ui:Project} field.
              Open {nav:projects} and open the project.
              Open {ui:Finance}, then {ui:Expenses}, to see each expense.
              Open {ui:Reports}, then {ui:Financial Summary}, to see money in and out together.",
             "Unaporekodi matumizi au ankara ya msambazaji, chagua mradi kwenye sehemu ya {ui:Project}.
              Fungua {nav:projects} kisha fungua mradi husika.
              Fungua {ui:Finance}, kisha {ui:Expenses}, kuona kila tumizi.
              Fungua {ui:Reports}, kisha {ui:Financial Summary}, kuona fedha zilizoingia na kutoka kwa pamoja."],
            ['proj', ['tenders'], 'Register a tender', 'Sajili zabuni',
             "Open {nav:tenders} and choose {ui:Add New Tender}.
              Enter the procuring entity and choose {ui:Next Step}.
              Enter the tender number, category and {ui:Submission Deadline}, then continue to the fee.
              Choose {ui:Finish & Submit}. Follow each stage from the tender's actions.",
             "Fungua {nav:tenders} kisha chagua {ui:Add New Tender}.
              Andika taasisi inayonunua kisha chagua {ui:Next Step}.
              Andika namba ya zabuni, kundi na {ui:Submission Deadline}, kisha endelea kwenye ada.
              Chagua {ui:Finish & Submit}. Fuatilia kila hatua kwenye vitendo vya zabuni hiyo."],
            ['proj', ['assets'], 'Record a company asset', 'Rekodi mali ya kampuni',
             "Open {nav:assets} and choose {ui:Add / Record Asset}.
              Enter the name, category, cost and purchase date.
              Choose {ui:Save Asset}.
              For yearly wear and tear, choose {ui:Run Depreciation}, then {ui:Preview}, then {ui:Post Depreciation}.",
             "Fungua {nav:assets} kisha chagua {ui:Add / Record Asset}.
              Andika jina, kundi, gharama na tarehe ya kununua.
              Chagua {ui:Save Asset}.
              Kwa uchakavu wa mwaka, chagua {ui:Run Depreciation}, kisha {ui:Preview}, kisha {ui:Post Depreciation}."],
            ['proj', ['maintenance'], 'Record a repair or service', 'Rekodi matengenezo',
             "Open {nav:maintenance} and choose {ui:Log Maintenance}.
              Choose the asset, the date and the type, and enter the cost.
              Enter the {ui:Next Due Date} so you know when it is due again.
              Choose {ui:Save Log}.",
             "Fungua {nav:maintenance} kisha chagua {ui:Log Maintenance}.
              Chagua mali, tarehe na aina, kisha andika gharama.
              Andika {ui:Next Due Date} ili ujue lini yanahitajika tena.
              Chagua {ui:Save Log}."],

            // ── Staff (Smart BMS) ───────────────────────────────────────────
            ['hr', ['employees'], 'Add an employee', 'Ongeza mfanyakazi',
             "Open {nav:employees} and choose {ui:Add Employee}.
              Fill in the five steps: personal, job, pay, contacts and bank. Choose {ui:Next} after each.
              Choose {ui:Save Employee}.
              Tip: Add the department in {nav:departments} and the job title in {nav:designations} first.",
             "Fungua {nav:employees} kisha chagua {ui:Add Employee}.
              Jaza hatua tano: binafsi, kazi, malipo, mawasiliano na benki. Chagua {ui:Next} baada ya kila moja.
              Chagua {ui:Save Employee}.
              Tip: Ongeza idara kwenye {nav:departments} na cheo kwenye {nav:designations} kwanza."],
            ['hr', ['attendance'], 'Mark attendance', 'Weka mahudhurio',
             "Open {nav:attendance} and choose the day.
              From each employee's actions, choose {ui:Mark Present}, {ui:Mark Absent} or {ui:Mark Late}.
              Use {ui:Weekly} or {ui:Monthly} to see the summary.",
             "Fungua {nav:attendance} kisha chagua siku.
              Kwenye vitendo vya kila mfanyakazi, chagua {ui:Mark Present}, {ui:Mark Absent} au {ui:Mark Late}.
              Tumia {ui:Weekly} au {ui:Monthly} kuona muhtasari."],
            ['hr', ['leaves'], 'Apply for leave or approve it', 'Omba likizo au iidhinishe',
             "Open {nav:leaves} and choose {ui:Apply for Leave}.
              Choose the employee, the {ui:Leave Type} and the dates, then choose {ui:Submit Leave Application}.
              A manager opens the same page and chooses {ui:Approve} or {ui:Reject} from its actions.",
             "Fungua {nav:leaves} kisha chagua {ui:Apply for Leave}.
              Chagua mfanyakazi, {ui:Leave Type} na tarehe, kisha chagua {ui:Submit Leave Application}.
              Meneja anafungua ukurasa huohuo na kuchagua {ui:Approve} au {ui:Reject} kwenye vitendo vyake."],
            ['hr', ['payroll'], 'Process payroll for the month', 'Andaa mishahara ya mwezi',
             "Open {nav:payroll} and choose {ui:Process Payroll}.
              Choose the {ui:Payroll Period}, choose {ui:Refresh Preview} and check the figures.
              Choose {ui:Execute Final Processing}.
              Tick the staff and choose {ui:Bulk Approve}.
              From each person's actions, choose {ui:Pay}, then {ui:Print Payslip}.",
             "Fungua {nav:payroll} kisha chagua {ui:Process Payroll}.
              Chagua {ui:Payroll Period}, chagua {ui:Refresh Preview} na kagua takwimu.
              Chagua {ui:Execute Final Processing}.
              Weka alama kwa wafanyakazi kisha chagua {ui:Bulk Approve}.
              Kwenye vitendo vya kila mtu, chagua {ui:Pay}, kisha {ui:Print Payslip}."],
            ['hr', ['salary_components'], 'Add an allowance or deduction', 'Ongeza posho au makato',
             "Open {nav:salary_components} and choose {ui:New Component}.
              Enter the name, choose the type and how it is calculated, and enter the value.
              Choose {ui:Save}. It is used the next time you process payroll.",
             "Fungua {nav:salary_components} kisha chagua {ui:New Component}.
              Andika jina, chagua aina na jinsi inavyokokotolewa, kisha andika kiwango.
              Chagua {ui:Save}. Itatumika utakapoandaa mishahara tena."],
            ['hr', ['employee_contracts'], 'Make or renew a staff contract', 'Andaa au huisha mkataba wa mfanyakazi',
             "Open {nav:employee_contracts} and choose {ui:New Contract}.
              Choose the employee, the type, the dates and the salary, then choose {ui:Save Draft}.
              When it is signed, choose {ui:Activate}.
              Before it ends, choose {ui:Renew}.",
             "Fungua {nav:employee_contracts} kisha chagua {ui:New Contract}.
              Chagua mfanyakazi, aina, tarehe na mshahara, kisha chagua {ui:Save Draft}.
              Ukisainiwa, chagua {ui:Activate}.
              Kabla haujaisha, chagua {ui:Renew}."],
            ['hr', ['employee_lifecycle'], 'Record a promotion, transfer or warning', 'Rekodi kupandishwa cheo, uhamisho au onyo',
             "Open {nav:employee_lifecycle} and choose {ui:New Action}.
              Choose the type and the employee, and fill in the details.
              Save it. A manager opens it and chooses {ui:Approve} or {ui:Reject}.",
             "Fungua {nav:employee_lifecycle} kisha chagua {ui:New Action}.
              Chagua aina na mfanyakazi, kisha jaza maelezo.
              Hifadhi. Meneja anaifungua na kuchagua {ui:Approve} au {ui:Reject}."],
            ['hr', ['recruitment'], 'Hire someone new', 'Ajiri mtu mpya',
             "Open {nav:recruitment} and choose {ui:New Opening}. Enter the job and save.
              Choose {ui:Add Candidate} for each person who applies.
              Open the candidate to {ui:Schedule} an interview and record the result.
              When you hire them, add them in {nav:employees} and choose {ui:Link Employee}.",
             "Fungua {nav:recruitment} kisha chagua {ui:New Opening}. Andika kazi kisha hifadhi.
              Chagua {ui:Add Candidate} kwa kila anayeomba.
              Fungua mwombaji ili kupanga usaili kwa {ui:Schedule} na kurekodi matokeo.
              Ukimwajiri, mwongeze kwenye {nav:employees} kisha chagua {ui:Link Employee}."],
            ['hr', ['hr_performance'], 'Appraise an employee', 'Tathmini utendaji wa mfanyakazi',
             "Open {nav:hr_performance}. Set the period under {ui:Cycles} first.
              Choose {ui:New Appraisal}, then the {ui:Cycle} and the employee.
              Give the scores and choose {ui:Submit}.
              A manager opens it and chooses {ui:Approve} or {ui:Reject}.",
             "Fungua {nav:hr_performance}. Weka kipindi kwanza kwenye {ui:Cycles}.
              Chagua {ui:New Appraisal}, kisha {ui:Cycle} na mfanyakazi.
              Weka alama kisha chagua {ui:Submit}.
              Meneja anaifungua na kuchagua {ui:Approve} au {ui:Reject}."],
            ['hr', ['trainings'], 'Plan staff training', 'Panga mafunzo ya wafanyakazi',
             "Open {nav:trainings} and choose {ui:New Training}. Enter the title, trainer and dates, then save.
              Choose {ui:View / Participants} to add the people attending.
              Choose {ui:Start} on the day and {ui:Complete} when it ends.",
             "Fungua {nav:trainings} kisha chagua {ui:New Training}. Andika kichwa, mkufunzi na tarehe, kisha hifadhi.
              Chagua {ui:View / Participants} kuongeza watakaohudhuria.
              Chagua {ui:Start} siku ya mafunzo na {ui:Complete} yakiisha."],
            ['hr', ['meetings'], 'Call a meeting', 'Itisha mkutano',
             "Open {nav:meetings} and choose {ui:New Meeting}.
              Enter the title, date, time and place, or choose {ui:Zoom}.
              Add the people attending and choose {ui:Save}.
              Afterwards, choose {ui:View / Attendance} to record who came.",
             "Fungua {nav:meetings} kisha chagua {ui:New Meeting}.
              Andika kichwa, tarehe, saa na mahali, au chagua {ui:Zoom}.
              Ongeza watakaohudhuria kisha chagua {ui:Save}.
              Baadaye, chagua {ui:View / Attendance} kurekodi waliohudhuria."],
            ['hr', ['employee_trips'], 'Request a business trip', 'Omba safari ya kikazi',
             "Open {nav:employee_trips} and choose {ui:New Trip Request}.
              Enter the employee, destination, purpose, dates and the advance needed.
              Choose {ui:Submit Request}. A manager chooses {ui:Approve} or {ui:Reject}.
              To pay the advance, choose {ui:Mark Paid}, then {ui:Post Payment}.",
             "Fungua {nav:employee_trips} kisha chagua {ui:New Trip Request}.
              Andika mfanyakazi, anakokwenda, sababu, tarehe na fedha za kutangulia.
              Chagua {ui:Submit Request}. Meneja anachagua {ui:Approve} au {ui:Reject}.
              Kulipa fedha hizo, chagua {ui:Mark Paid}, kisha {ui:Post Payment}."],
            ['hr', ['announcements'], 'Send an announcement to staff', 'Tuma tangazo kwa wafanyakazi',
             "Open {nav:announcements} and choose {ui:New Announcement}.
              Write the title and message, and choose the {ui:Audience}.
              Choose {ui:Save Draft}, then {ui:Publish} when it is ready.",
             "Fungua {nav:announcements} kisha chagua {ui:New Announcement}.
              Andika kichwa na ujumbe, kisha chagua {ui:Audience}.
              Chagua {ui:Save Draft}, kisha {ui:Publish} likiwa tayari."],
            ['hr', ['company_calendar'], 'Set working days and holidays', 'Weka siku za kazi na sikukuu',
             "Open {nav:company_calendar}.
              Tick the days you work and choose {ui:Save Working Days}.
              Choose {ui:New Holiday} for each public holiday, then {ui:Save}.",
             "Fungua {nav:company_calendar}.
              Weka alama siku mnazofanya kazi kisha chagua {ui:Save Working Days}.
              Chagua {ui:New Holiday} kwa kila sikukuu, kisha {ui:Save}."],

            // ── Documents & messages ────────────────────────────────────────
            ['docs', ['document_library'], 'Keep a document in the library', 'Hifadhi hati kwenye maktaba',
             "Open {nav:document_library} and choose {ui:Upload Document}.
              Enter the title, choose the {ui:Access Level} and the {ui:Expire Date} if it has one.
              Choose the file, then {ui:Start Upload}.",
             "Fungua {nav:document_library} kisha chagua {ui:Upload Document}.
              Andika kichwa, chagua {ui:Access Level} na {ui:Expire Date} kama ipo.
              Chagua faili, kisha {ui:Start Upload}."],
            ['docs', ['e_signatures'], 'Sign a document', 'Saini hati',
             "Open {nav:e_signatures}. The first time, choose {ui:Draw Signature}, then {ui:Save Signature}.
              Choose {ui:Sign Document} and select or upload the document.
              Choose your signature and where it goes, accept the terms and choose {ui:Apply Signature}.
              Choose {ui:Download Signed Document}.",
             "Fungua {nav:e_signatures}. Mara ya kwanza, chagua {ui:Draw Signature}, kisha {ui:Save Signature}.
              Chagua {ui:Sign Document} kisha chagua au pakia hati.
              Chagua sahihi yako na mahali pa kuiweka, kubali masharti kisha chagua {ui:Apply Signature}.
              Chagua {ui:Download Signed Document}."],
            ['docs', ['digital_stamp'], 'Stamp a document', 'Piga muhuri hati',
             "Open {nav:digital_stamp} and choose {ui:Stamp a Document}.
              Choose the file and the stamp, and place it where you want it.
              Choose {ui:Stamp document}, then {ui:Download stamped copy}.
              Tip: Add your stamp in {ui:Stamp Library} first.",
             "Fungua {nav:digital_stamp} kisha chagua {ui:Stamp a Document}.
              Chagua faili na muhuri, kisha uweke unapotaka.
              Chagua {ui:Stamp document}, kisha {ui:Download stamped copy}.
              Tip: Ongeza muhuri wako kwenye {ui:Stamp Library} kwanza."],
            ['docs', ['compliance_documents'], 'Track licences and certificates', 'Fuatilia leseni na vyeti',
             "Open {nav:compliance_documents} and choose {ui:Upload Compliance Doc}.
              Enter the name, category, number and {ui:Expiry Date}, and choose the file.
              Choose {ui:Save Record}. The list shows what is about to expire.",
             "Fungua {nav:compliance_documents} kisha chagua {ui:Upload Compliance Doc}.
              Andika jina, kundi, namba na {ui:Expiry Date}, kisha chagua faili.
              Chagua {ui:Save Record}. Orodha inaonyesha vinavyokaribia kuisha muda."],
            ['docs', ['message_center'], 'Send a message to a colleague', 'Tuma ujumbe kwa mwenzako',
             "Open {nav:message_center} and choose {ui:Compose Message}.
              Choose the {ui:Recipients} and write the subject and message.
              Choose {ui:Send Message}.",
             "Fungua {nav:message_center} kisha chagua {ui:Compose Message}.
              Chagua {ui:Recipients} na andika kichwa na ujumbe.
              Chagua {ui:Send Message}."],

            // ── Reports ─────────────────────────────────────────────────────
            ['rep', ['sales_report'], 'See your sales for a day or a month', 'Ona mauzo yako ya siku au mwezi',
             "Open {nav:sales_report}.
              Choose {ui:Today}, {ui:This Week}, {ui:This Month} or your own dates.
              Read the totals, or choose {ui:Print}.",
             "Fungua {nav:sales_report}.
              Chagua {ui:Today}, {ui:This Week}, {ui:This Month} au tarehe zako.
              Soma jumla, au chagua {ui:Print}."],
            ['rep', ['pos_profit_report'], 'See how much profit you made', 'Ona umepata faida kiasi gani',
             "Open {nav:pos_profit_report}.
              Choose the period, for example this month.
              It shows what you sold, what those items cost you, and the profit.",
             "Fungua {nav:pos_profit_report}.
              Chagua kipindi, kwa mfano mwezi huu.
              Inaonyesha ulichouza, gharama ya bidhaa hizo na faida."],
            ['rep', ['income_statement'], 'See profit or loss', 'Ona faida au hasara',
             "Open {nav:income_statement}.
              Choose the {ui:Period Start} and {ui:Period End}, and one project if you want.
              Choose {ui:Update Analysis}. Net profit is at the bottom.
              Tip: Only approved documents are counted.",
             "Fungua {nav:income_statement}.
              Chagua {ui:Period Start} na {ui:Period End}, na mradi mmoja ukitaka.
              Chagua {ui:Update Analysis}. Faida halisi iko chini.
              Tip: Hati zilizoidhinishwa tu ndizo zinahesabiwa."],
            ['rep', ['balance_sheet'], 'See what the company owns and owes', 'Ona kampuni inamiliki na inadaiwa nini',
             "Open {nav:balance_sheet}.
              Choose the date and choose {ui:Update}.
              Read assets, liabilities and equity, or choose {ui:Print Report}.",
             "Fungua {nav:balance_sheet}.
              Chagua tarehe kisha chagua {ui:Update}.
              Soma mali, madeni na mtaji, au chagua {ui:Print Report}."],
            ['rep', ['ar_aging'], 'See who owes you money', 'Ona nani unamdai fedha',
             "Open {nav:ar_aging} to see unpaid invoices, grouped by how late they are.
              For one customer, open {nav:customer_statement}, choose the customer and the dates.
              Choose {ui:Print} to send them their statement.",
             "Fungua {nav:ar_aging} kuona ankara ambazo hazijalipwa, kulingana na zilivyochelewa.
              Kwa mteja mmoja, fungua {nav:customer_statement}, chagua mteja na tarehe.
              Chagua {ui:Print} ili kumtumia taarifa yake."],
            ['rep', ['ap_aging'], 'See what you owe suppliers', 'Ona wasambazaji wanakudai kiasi gani',
             "Open {nav:ap_aging} to see unpaid bills, grouped by how late they are.
              For one supplier, open {nav:vendor_statement}, choose the supplier and the dates.
              To pay, open {nav:received_invoices}.",
             "Fungua {nav:ap_aging} kuona ankara ambazo hujalipa, kulingana na zilivyochelewa.
              Kwa msambazaji mmoja, fungua {nav:vendor_statement}, chagua msambazaji na tarehe.
              Kulipa, fungua {nav:received_invoices}."],
            ['rep', ['tax_report'], 'See the VAT for a period', 'Ona VAT ya kipindi',
             "Open {nav:tax_report}.
              Choose the dates and choose {ui:Apply}.
              Compare the VAT on sales with the VAT on purchases, or choose {ui:Print}.",
             "Fungua {nav:tax_report}.
              Chagua tarehe kisha chagua {ui:Apply}.
              Linganisha VAT ya mauzo na VAT ya manunuzi, au chagua {ui:Print}."],
            ['rep', ['audit_logs'], 'See who changed what', 'Ona nani alibadilisha nini',
             "Open {nav:audit_logs}.
              Choose the person or the dates you want to check.
              Each line shows who did it, what they did and when.",
             "Fungua {nav:audit_logs}.
              Chagua mtu au tarehe unazotaka kukagua.
              Kila mstari unaonyesha aliyefanya, alichofanya na lini."],

            // ── Settings & users ────────────────────────────────────────────
            ['set', ['system_settings'], 'Add a user and choose their role', 'Ongeza mtumiaji na chagua jukumu lake',
             "Open {nav:system_settings}, open {ui:All settings} and choose {ui:Users}.
              Choose {ui:Add New User}. Enter the username, name, password and {ui:Role}.
              Choose {ui:Create User}. The role decides which menus they see.",
             "Fungua {nav:system_settings}, fungua {ui:All settings} kisha chagua {ui:Users}.
              Chagua {ui:Add New User}. Andika jina la kuingilia, jina, nenosiri na {ui:Role}.
              Chagua {ui:Create User}. Jukumu ndilo linaamua menyu anazoona."],
            ['set', ['system_settings'], 'Choose what each role can do', 'Chagua kila jukumu linaruhusiwa nini',
             "Open {nav:system_settings}, open {ui:All settings} and choose {ui:Roles & Permissions}.
              Choose {ui:Add Role}, or edit one that is there.
              Tick what the role may view, create, edit, delete and approve.
              Choose {ui:Save Access Level}.",
             "Fungua {nav:system_settings}, fungua {ui:All settings} kisha chagua {ui:Roles & Permissions}.
              Chagua {ui:Add Role}, au hariri lililopo.
              Weka alama kwa kila kitu jukumu hilo linaruhusiwa kuona, kuongeza, kuhariri, kufuta na kuidhinisha.
              Chagua {ui:Save Access Level}."],
            ['set', ['system_settings'], 'Set your company name, logo and TIN', 'Weka jina, nembo na TIN ya kampuni',
             "Open {nav:system_settings}, open {ui:All settings} and choose {ui:Company Profile}.
              Enter the name, addresses, TIN and VRN, and choose the logo.
              Choose {ui:Save Changes}. They appear on printed documents.",
             "Fungua {nav:system_settings}, fungua {ui:All settings} kisha chagua {ui:Company Profile}.
              Andika jina, anwani, TIN na VRN, kisha chagua nembo.
              Chagua {ui:Save Changes}. Vinaonekana kwenye hati zinazochapishwa."],

            // ── Restaurant (Smart POS) ──────────────────────────────────────
            ['rest', ['rest_tables'], 'Take an order at a table', 'Chukua oda ya mezani',
             "Open {nav:rest_tables} and tap the table.
              Tap the dishes and drinks to add them.
              Choose {ui:Send order}. If you have no kitchen screen, choose {ui:Save to table} and tell the cook.
              Tip: Tap the same table again to add more. The bill stays on the table until it is paid.",
             "Fungua {nav:rest_tables} kisha gusa meza.
              Gusa vyakula na vinywaji kuviongeza.
              Chagua {ui:Send order}. Kama huna skrini ya jikoni, chagua {ui:Save to table} na umwambie mpishi.
              Tip: Gusa meza hiyo tena kuongeza vingine. Bili inabaki kwenye meza hadi ilipwe."],
            ['rest', ['rest_tables'], 'Take payment for a table or split the bill', 'Pokea malipo ya meza au gawanya bili',
             "Open {nav:rest_tables} and tap the table with the open bill.
              Everyone paying together? Choose the {ui:Payment Method}, then {ui:PROCESS PAYMENT}.
              Paying separately? Choose {ui:Split bill}, pick what is paid now, then {ui:Continue to payment}.
              Tip: What is not paid stays on the table.",
             "Fungua {nav:rest_tables} kisha gusa meza yenye bili.
              Wanalipa kwa pamoja? Chagua {ui:Payment Method}, kisha {ui:PROCESS PAYMENT}.
              Kila mtu analipa chake? Chagua {ui:Split bill}, chagua vinavyolipwa sasa, kisha {ui:Continue to payment}.
              Tip: Ambacho hakijalipwa kinabaki kwenye meza."],
            ['rest', ['rest_tables'], 'Take a take-away order', 'Chukua oda ya kubeba',
             "Open {nav:rest_tables} and choose {ui:Take away}.
              Tap the dishes and drinks.
              Take the payment, or choose {ui:Hold} until the customer comes back.",
             "Fungua {nav:rest_tables} kisha chagua {ui:Take away}.
              Gusa vyakula na vinywaji.
              Pokea malipo, au chagua {ui:Hold} hadi mteja arudi."],
            ['rest', ['rest_tables'], 'Move or join tables', 'Hamisha au unganisha meza',
             "Open {nav:rest_tables}.
              On the table with the order, choose {ui:Move / Join}.
              Choose a free table to move the guests, or a table with an order to make one bill.",
             "Fungua {nav:rest_tables}.
              Kwenye meza yenye oda, chagua {ui:Move / Join}.
              Chagua meza iliyo wazi kuwahamisha wageni, au meza yenye oda ili iwe bili moja."],
            ['rest', ['rest_tables'], 'Add your tables', 'Ongeza meza zako',
             "Open {nav:rest_tables} and tap the settings button ({ui:Manage tables}).
              Choose {ui:Add Floor} for each area, for example Inside or Garden.
              Choose {ui:Add Table}, or {ui:Add several tables} to add many at once.",
             "Fungua {nav:rest_tables} kisha gusa kitufe cha mipangilio ({ui:Manage tables}).
              Chagua {ui:Add Floor} kwa kila eneo, kwa mfano Ndani au Bustani.
              Chagua {ui:Add Table}, au {ui:Add several tables} kuongeza nyingi kwa pamoja."],
            ['rest', ['rest_kitchen'], 'See and finish orders in the kitchen', 'Ona na kamilisha oda jikoni',
             "Open {nav:rest_kitchen}. New orders appear by themselves.
              Choose {ui:Advance} on an order when you start cooking it.
              Choose {ui:Advance} again when the food is ready, so the waiter can collect it.
              Tip: No orders here? An admin must choose {ui:Turn on kitchen screen} first.",
             "Fungua {nav:rest_kitchen}. Oda mpya zinaonekana zenyewe.
              Chagua {ui:Advance} kwenye oda unapoanza kuipika.
              Chagua {ui:Advance} tena chakula kikiwa tayari, ili mhudumu akichukue.
              Tip: Huoni oda hapa? Msimamizi achague {ui:Turn on kitchen screen} kwanza."],
            ['rest', ['rest_menu'], 'Add a dish or drink to the menu', 'Ongeza chakula au kinywaji kwenye menyu',
             "Open {nav:rest_menu} and choose {ui:Add Item}.
              Choose {ui:Dish (cooked here)} for food you cook, or {ui:Bought item (has stock)} for soda and water.
              Enter the name, group and selling price.
              Choose {ui:Save}. It can be ordered straight away.",
             "Fungua {nav:rest_menu} kisha chagua {ui:Add Item}.
              Chagua {ui:Dish (cooked here)} kwa chakula unachopika, au {ui:Bought item (has stock)} kwa soda na maji.
              Andika jina, kundi na bei ya kuuza.
              Chagua {ui:Save}. Kinaweza kuagizwa mara moja."],
            ['rest', ['rest_menu'], 'Mark a dish as sold out', 'Weka chakula kuwa kimeisha',
             "Open {nav:rest_menu} and find the dish.
              Turn off its switch. It shows {ui:Sold out} and waiters cannot order it.
              Turn the switch on again when you have it.",
             "Fungua {nav:rest_menu} kisha tafuta chakula hicho.
              Zima swichi yake. Kinaonyesha {ui:Sold out} na wahudumu hawawezi kukiagiza.
              Washa swichi tena ukiwa nacho."],
            ['rest', ['rest_menu'], 'Know the profit on each plate', 'Jua faida ya kila sahani',
             "Open {nav:rest_menu} and choose {ui:Recipe} from the actions of the dish.
              Enter how many plates it makes and use {ui:Add an ingredient} for each one.
              Add costs like charcoal or spices under {ui:Other costs for the whole pot}, then save.
              The menu now shows the cost and the profit of one plate.",
             "Fungua {nav:rest_menu} kisha chagua {ui:Recipe} kwenye vitendo vya chakula hicho.
              Andika kinatoa sahani ngapi na tumia {ui:Add an ingredient} kwa kila kiungo.
              Ongeza gharama kama mkaa au viungo vidogo kwenye {ui:Other costs for the whole pot}, kisha hifadhi.
              Sasa menyu inaonyesha gharama na faida ya sahani moja."],
            ['rest', ['rest_cooking'], 'Plan what to cook today', 'Panga cha kupika leo',
             "Open {nav:rest_cooking}.
              Choose the {ui:Dish} and {ui:How many pots?}. It shows the plates, the cost and the expected profit.
              Choose {ui:Start cooking}.
              At the end of the day, close it by entering {ui:Plates left}.",
             "Fungua {nav:rest_cooking}.
              Chagua {ui:Dish} na {ui:How many pots?}. Inaonyesha sahani, gharama na faida inayotarajiwa.
              Chagua {ui:Start cooking}.
              Mwisho wa siku, funga kwa kuandika {ui:Plates left}."],
            ['rest', ['rest_reservations'], 'Book a table for a guest', 'Weka nafasi ya meza kwa mgeni',
             "Open {nav:rest_reservations} and choose {ui:New Reservation}.
              Enter the guest's name and phone, the {ui:Table}, the {ui:Party Size} and the time.
              Choose {ui:Save}.",
             "Fungua {nav:rest_reservations} kisha chagua {ui:New Reservation}.
              Andika jina na simu ya mgeni, {ui:Table}, {ui:Party Size} na muda.
              Chagua {ui:Save}."],
            ['rest', ['rest_purchases'], 'Buy ingredients and drinks', 'Nunua viungo na vinywaji',
             "Open {nav:rest_purchases}.
              Choose {ui:Counted item} for things you keep, like rice and soda, or {ui:Something else} for market shopping.
              Enter the item, the quantity and the price, and whether it is {ui:Paid}, {ui:Partly paid} or {ui:Credit}.
              Choose {ui:Save purchase}.
              Tip: To pay a debt later, open {ui:Suppliers you owe}.",
             "Fungua {nav:rest_purchases}.
              Chagua {ui:Counted item} kwa vitu unavyohifadhi, kama mchele na soda, au {ui:Something else} kwa manunuzi ya sokoni.
              Andika kitu, kiasi na bei, na kama ni {ui:Paid}, {ui:Partly paid} au {ui:Credit}.
              Chagua {ui:Save purchase}.
              Tip: Kulipa deni baadaye, fungua {ui:Suppliers you owe}."],
            ['rest', ['online_orders'], 'Handle orders from your online menu', 'Shughulikia oda za menyu ya mtandaoni',
             "Open {nav:online_orders}. New orders appear by themselves.
              Choose {ui:Accept} to send it to the kitchen, or {ui:Reject} and give the reason.
              Choose {ui:Ready} when the food is ready.
              Tip: Choose {ui:Share menu} to send customers your menu link.",
             "Fungua {nav:online_orders}. Oda mpya zinaonekana zenyewe.
              Chagua {ui:Accept} kuituma jikoni, au {ui:Reject} na utoe sababu.
              Chagua {ui:Ready} chakula kikiwa tayari.
              Tip: Chagua {ui:Share menu} kuwatumia wateja kiungo cha menyu yako."],
            ['rest', ['credit_customers'], 'Collect a debt from a customer', 'Pokea deni kutoka kwa mteja',
             "Open {nav:credit_customers}. It lists everyone who owes you.
              Open the customer and record the repayment: the {ui:Amount} and the {ui:Payment Method}.
              Choose {ui:Record Payment}. The debt goes down.",
             "Fungua {nav:credit_customers}. Inaorodhesha wote unaowadai.
              Fungua mteja na rekodi malipo: {ui:Amount} na {ui:Payment Method}.
              Chagua {ui:Record Payment}. Deni linapungua."],
            ['rest', ['rest_sales'], 'See restaurant sales and best dishes', 'Ona mauzo ya mgahawa na vyakula vinavyouzwa zaidi',
             "Open {nav:rest_sales}.
              Choose the dates and choose {ui:Show}.
              See sales by order type, and the dishes and drinks sold.",
             "Fungua {nav:rest_sales}.
              Chagua tarehe kisha chagua {ui:Show}.
              Ona mauzo kwa aina ya oda, na vyakula na vinywaji vilivyouzwa."],
            ['rest', ['rest_waste'], 'See food wasted or cancelled', 'Ona chakula kilichoharibika au kughairiwa',
             "Open {nav:rest_waste}.
              Choose the dates and choose {ui:Show}.
              See cancelled orders, plates {ui:Cooked, not sold} and {ui:Spoiled stock}.",
             "Fungua {nav:rest_waste}.
              Chagua tarehe kisha chagua {ui:Show}.
              Ona oda zilizoghairiwa, {ui:Cooked, not sold} na {ui:Spoiled stock}."],
        ];
        foreach ($g as &$r) {
            for ($i = 4; $i < 8; $i++) $r[$i] = isset($r[$i]) ? supportGuideSteps($r[$i]) : '';
        }
        return $done = $g;
    }
}
