-- Sprint 16: hardware (A aanraden, B verkopen, C verhuren), aanvragen, factuurregels en printen
-- zonder pc (Epson Server Direct Print).

-- V1: de catalogus (één lijst voor alle verenigingen, beheerd in platformbeheer).
CREATE TABLE POS_hw_products (
    id               BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    category         VARCHAR(20)      NOT NULL,
    name             VARCHAR(80)      NOT NULL,
    text_nl          VARCHAR(400)     NULL,
    text_fr          VARCHAR(400)     NULL,
    text_en          VARCHAR(400)     NULL,
    label            VARCHAR(12)      NOT NULL DEFAULT 'compatible' COMMENT 'tested, compatible, unsupported',
    tested_on        DATE             NULL,
    direct_print     TINYINT(1)       NOT NULL DEFAULT 0 COMMENT '1 = kan zonder pc printen (Epson Server Direct Print)',
    link_url         VARCHAR(500)     NULL COMMENT 'A: partnerlink naar een webwinkel',
    link_shop        VARCHAR(60)      NULL,
    image            MEDIUMBLOB       NULL COMMENT 'Foto (max. 500 kB), in de databank: mee in back-ups',
    image_type       VARCHAR(20)      NULL,
    sort_order       SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    is_active        TINYINT(1)       NOT NULL DEFAULT 1,
    created_at       DATETIME(3)      NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at       DATETIME(3)      NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    CONSTRAINT chk_pos_hw_products_label CHECK (label IN ('tested', 'compatible', 'unsupported')),
    CONSTRAINT chk_pos_hw_products_category CHECK (category IN ('tablet', 'phone', 'stand', 'printer', 'kitchen_printer', 'mobile_printer', 'kitchen_screen', 'bridge', 'drawer', 'terminal', 'scanner', 'internet', 'accessory'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- V4/V5: pakketten om te kopen (sale) of te huren (rental).
CREATE TABLE POS_hw_bundles (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    kind              VARCHAR(8)      NOT NULL,
    name              VARCHAR(80)     NOT NULL,
    text_nl           VARCHAR(600)    NULL,
    text_fr           VARCHAR(600)    NULL,
    text_en           VARCHAR(600)    NULL,
    price_cents       INT UNSIGNED    NOT NULL COMMENT 'Verkoop: prijs incl. btw; verhuur: prijs per huurperiode incl. btw',
    deposit_cents     INT UNSIGNED    NOT NULL DEFAULT 0 COMMENT 'Verhuur: borg',
    shipping_cents    INT UNSIGNED    NOT NULL DEFAULT 0 COMMENT 'Verzendkosten (0 = alleen afhalen of gratis)',
    can_ship          TINYINT(1)      NOT NULL DEFAULT 1,
    can_pickup        TINYINT(1)      NOT NULL DEFAULT 1,
    is_active         TINYINT(1)      NOT NULL DEFAULT 1,
    sort_order        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    created_at        DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    CONSTRAINT chk_pos_hw_bundles_kind CHECK (kind IN ('sale', 'rental'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_hw_bundle_items (
    bundle_id  BIGINT UNSIGNED  NOT NULL,
    product_id BIGINT UNSIGNED  NOT NULL,
    quantity   TINYINT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (bundle_id, product_id),
    CONSTRAINT fk_pos_hw_bundle_items_bundle FOREIGN KEY (bundle_id) REFERENCES POS_hw_bundles (id) ON DELETE CASCADE ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_hw_bundle_items_product FOREIGN KEY (product_id) REFERENCES POS_hw_products (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_hw_bundle_items_qty CHECK (quantity BETWEEN 1 AND 20)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- V5: voorraad per stuk (serienummer) voor de verhuur.
CREATE TABLE POS_hw_units (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    product_id  BIGINT UNSIGNED NOT NULL,
    serial      VARCHAR(60)     NOT NULL,
    state       VARCHAR(12)     NOT NULL DEFAULT 'available' COMMENT 'available, maintenance, sold, retired',
    note        VARCHAR(200)    NULL,
    created_at  DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_hw_units_serial (product_id, serial),
    CONSTRAINT fk_pos_hw_units_product FOREIGN KEY (product_id) REFERENCES POS_hw_products (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_hw_units_state CHECK (state IN ('available', 'maintenance', 'sold', 'retired'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- V4: bestellingen (B).
CREATE TABLE POS_hw_orders (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id    BIGINT UNSIGNED NOT NULL,
    status             VARCHAR(12)     NOT NULL DEFAULT 'ordered' COMMENT 'ordered, paid, shipped, delivered, cancelled',
    delivery           VARCHAR(8)      NOT NULL COMMENT 'ship of pickup',
    address            VARCHAR(400)    NULL,
    phone              VARCHAR(30)     NULL,
    shipping_cents     INT UNSIGNED    NOT NULL DEFAULT 0,
    total_cents        INT UNSIGNED    NOT NULL,
    mollie_payment_id  VARCHAR(40)     NULL,
    tracking           VARCHAR(100)    NULL,
    note               VARCHAR(400)    NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    created_at         DATETIME(3)     NOT NULL,
    paid_at            DATETIME(3)     NULL,
    shipped_at         DATETIME(3)     NULL,
    delivered_at       DATETIME(3)     NULL,
    cancelled_at       DATETIME(3)     NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_hw_orders_org_id (organization_id, id),
    UNIQUE KEY uq_pos_hw_orders_payment (mollie_payment_id),
    CONSTRAINT fk_pos_hw_orders_org FOREIGN KEY (organization_id) REFERENCES POS_organizations (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_hw_orders_status CHECK (status IN ('ordered', 'paid', 'shipped', 'delivered', 'cancelled')),
    CONSTRAINT chk_pos_hw_orders_delivery CHECK (delivery IN ('ship', 'pickup'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_hw_order_lines (
    id               BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    organization_id  BIGINT UNSIGNED  NOT NULL,
    order_id         BIGINT UNSIGNED  NOT NULL,
    bundle_id        BIGINT UNSIGNED  NOT NULL,
    name             VARCHAR(80)      NOT NULL COMMENT 'Momentopname',
    quantity         TINYINT UNSIGNED NOT NULL,
    unit_price_cents INT UNSIGNED     NOT NULL COMMENT 'Momentopname, incl. btw',
    PRIMARY KEY (id),
    CONSTRAINT fk_pos_hw_order_lines_order FOREIGN KEY (organization_id, order_id) REFERENCES POS_hw_orders (organization_id, id) ON DELETE CASCADE ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_hw_order_lines_bundle FOREIGN KEY (bundle_id) REFERENCES POS_hw_bundles (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_hw_order_lines_qty CHECK (quantity BETWEEN 1 AND 20)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- V5: verhuur (C): standaard van donderdag tot maandag.
CREATE TABLE POS_hw_rentals (
    id                      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id         BIGINT UNSIGNED NOT NULL,
    bundle_id               BIGINT UNSIGNED NOT NULL,
    starts_on               DATE            NOT NULL COMMENT 'Ophalen of levering (donderdag)',
    ends_on                 DATE            NOT NULL COMMENT 'Terugbrengen (maandag)',
    status                  VARCHAR(12)     NOT NULL DEFAULT 'reserved' COMMENT 'reserved, paid, out, returned, closed, cancelled',
    delivery                VARCHAR(8)      NOT NULL,
    address                 VARCHAR(400)    NULL,
    phone                   VARCHAR(30)     NULL,
    price_cents             INT UNSIGNED    NOT NULL,
    deposit_cents           INT UNSIGNED    NOT NULL,
    shipping_cents          INT UNSIGNED    NOT NULL DEFAULT 0,
    damage_cents            INT UNSIGNED    NOT NULL DEFAULT 0,
    damage_note             VARCHAR(400)    NULL,
    deposit_refunded_cents  INT UNSIGNED    NULL,
    mollie_payment_id       VARCHAR(40)     NULL,
    checklist               JSON            NULL COMMENT 'Ophalen/terugbrengen: per stuk aanwezig/schade',
    prepared                JSON            NULL COMMENT 'Klaargezette toestellen en printer bij de vereniging (om na de huur te ontkoppelen)',
    created_by_user_id      BIGINT UNSIGNED NULL,
    created_at              DATETIME(3)     NOT NULL,
    paid_at                 DATETIME(3)     NULL,
    out_at                  DATETIME(3)     NULL,
    returned_at             DATETIME(3)     NULL,
    closed_at               DATETIME(3)     NULL,
    cancelled_at            DATETIME(3)     NULL,
    reminded_at             DATETIME(3)     NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_hw_rentals_org_id (organization_id, id),
    UNIQUE KEY uq_pos_hw_rentals_payment (mollie_payment_id),
    KEY ix_pos_hw_rentals_period (bundle_id, starts_on, ends_on),
    CONSTRAINT fk_pos_hw_rentals_org FOREIGN KEY (organization_id) REFERENCES POS_organizations (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_hw_rentals_bundle FOREIGN KEY (bundle_id) REFERENCES POS_hw_bundles (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_hw_rentals_status CHECK (status IN ('reserved', 'paid', 'out', 'returned', 'closed', 'cancelled')),
    CONSTRAINT chk_pos_hw_rentals_period CHECK (ends_on > starts_on),
    CONSTRAINT chk_pos_hw_rentals_delivery CHECK (delivery IN ('ship', 'pickup'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Welke stuks bij een huur horen (nooit twee keer hetzelfde stuk in dezelfde periode: gecontroleerd met vergrendeling).
CREATE TABLE POS_hw_rental_units (
    organization_id BIGINT UNSIGNED NOT NULL,
    rental_id       BIGINT UNSIGNED NOT NULL,
    unit_id         BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (rental_id, unit_id),
    KEY ix_pos_hw_rental_units_unit (unit_id),
    CONSTRAINT fk_pos_hw_rental_units_rental FOREIGN KEY (organization_id, rental_id) REFERENCES POS_hw_rentals (organization_id, id) ON DELETE CASCADE ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_hw_rental_units_unit FOREIGN KEY (unit_id) REFERENCES POS_hw_units (id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- V7: aanvragen via de website, zonder account (na 1 jaar gewist).
CREATE TABLE POS_hw_requests (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    kind          VARCHAR(8)      NOT NULL COMMENT 'order, rental, advice',
    bundle_id     BIGINT UNSIGNED NULL,
    name          VARCHAR(80)     NOT NULL,
    email         VARCHAR(190)    NOT NULL,
    organization  VARCHAR(120)    NULL,
    phone         VARCHAR(30)     NULL,
    wanted_date   DATE            NULL,
    message       VARCHAR(1000)   NULL,
    lang          CHAR(2)         NOT NULL DEFAULT 'nl',
    ip_prefix     VARCHAR(45)     NULL,
    created_at    DATETIME(3)     NOT NULL,
    handled_at    DATETIME(3)     NULL,
    PRIMARY KEY (id),
    KEY ix_pos_hw_requests_open (handled_at, created_at),
    CONSTRAINT fk_pos_hw_requests_bundle FOREIGN KEY (bundle_id) REFERENCES POS_hw_bundles (id) ON DELETE SET NULL ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_hw_requests_kind CHECK (kind IN ('order', 'rental', 'advice'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- V4: echte factuurregels (hardware); facturen van het abonnement blijven één omschrijving.
CREATE TABLE POS_invoice_lines (
    id               BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    invoice_id       BIGINT UNSIGNED  NOT NULL,
    description      VARCHAR(200)     NOT NULL,
    quantity         SMALLINT         NOT NULL,
    unit_price_cents INT              NOT NULL COMMENT 'Incl. btw',
    total_cents      INT              NOT NULL COMMENT 'Incl. btw',
    PRIMARY KEY (id),
    KEY ix_pos_invoice_lines_invoice (invoice_id),
    CONSTRAINT fk_pos_invoice_lines_invoice FOREIGN KEY (invoice_id) REFERENCES POS_invoices (id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- V6: printen zonder pc (Epson Server Direct Print). De printer haalt zelf de bonnen op met een
-- geheime sleutel in het adres (in de databank alleen de SHA-256).
ALTER TABLE POS_printers
    DROP CONSTRAINT chk_pos_printers_driver,
    MODIFY address VARCHAR(100) NULL COMMENT 'IP of hostnaam in het lokale netwerk (alleen via de print-bridge)',
    ADD COLUMN sdp_token_hash CHAR(64) NULL COMMENT 'Epson Server Direct Print: SHA-256 van de sleutel' AFTER bridge_device_id,
    ADD UNIQUE KEY uq_pos_printers_sdp (sdp_token_hash),
    ADD CONSTRAINT chk_pos_printers_driver CHECK (driver IN ('bridge', 'epson_sdp'));

-- Startcatalogus (aan te vullen in platformbeheer). Zonder prijzen en zonder partnerlinks; alles
-- "compatibel" tot het echt getest is (dan in platformbeheer op "getest" zetten met de datum).
INSERT INTO POS_hw_products (category, name, text_nl, text_fr, text_en, label, direct_print, sort_order) VALUES
('tablet', 'Apple iPad (10e generatie of nieuwer)', 'Vlot en lang ondersteund met updates. Ideaal aan de toog.', 'Rapide et longtemps mis à jour. Idéal au comptoir.', 'Fast and supported with updates for years. Ideal at the bar.', 'compatible', 0, 10),
('tablet', 'Samsung Galaxy Tab A9+', 'Betaalbare Android-tablet van 11 inch voor de toog of als keukenscherm.', 'Tablette Android 11 pouces abordable, au comptoir ou en cuisine.', 'Affordable 11-inch Android tablet for the bar or as a kitchen screen.', 'compatible', 0, 20),
('tablet', 'Samsung Galaxy Tab Active5', 'Robuust en waterdicht: voor buiten, tenten en festivals.', 'Robuste et étanche : pour l''extérieur, les tentes et les festivals.', 'Rugged and waterproof: for outdoors, tents and festivals.', 'compatible', 0, 30),
('phone', 'Samsung Galaxy XCover7', 'Stevige gsm om aan tafel op te nemen.', 'Smartphone robuste pour prendre les commandes à table.', 'Rugged phone for taking orders at the table.', 'compatible', 0, 40),
('printer', 'Epson TM-m30III', 'Netwerkbonprinter met Server Direct Print: werkt zonder pc, haalt de bonnen zelf op via internet.', 'Imprimante réseau avec Server Direct Print : fonctionne sans PC.', 'Network receipt printer with Server Direct Print: works without a PC.', 'compatible', 1, 50),
('printer', 'Epson TM-T20III (Ethernet)', 'Betrouwbare, goedkope bonprinter. Via de print-bridge (pc of Raspberry Pi).', 'Imprimante fiable et bon marché. Via le print-bridge (PC ou Raspberry Pi).', 'Reliable, low-cost receipt printer. Via the print bridge (PC or Raspberry Pi).', 'compatible', 0, 60),
('kitchen_printer', 'Epson TM-U220 (Ethernet)', 'Matrixprinter voor de keuken: kan tegen hitte, geen thermisch papier dat zwart wordt.', 'Imprimante matricielle pour la cuisine : résiste à la chaleur.', 'Impact printer for the kitchen: copes with heat, no thermal paper turning black.', 'compatible', 0, 70),
('mobile_printer', 'Epson TM-P20II', 'Kleine draagbare printer (58 mm) voor terrassen en evenementen.', 'Petite imprimante portable (58 mm) pour terrasses et événements.', 'Small portable printer (58 mm) for terraces and events.', 'compatible', 0, 80),
('printer', 'Bluetooth-bonprinters zonder netwerk', 'Niet ondersteund: een browser kan niet rechtstreeks naar Bluetooth printen. Kies een printer met netwerkaansluiting.', 'Non pris en charge : choisissez une imprimante réseau.', 'Not supported: choose a printer with a network connection.', 'unsupported', 0, 90),
('bridge', 'Raspberry Pi 5 (print-bridge)', 'Kleine, zuinige computer die de print-bridge draait voor printers zonder Server Direct Print.', 'Petit ordinateur économe qui fait tourner le print-bridge.', 'Small, low-power computer running the print bridge.', 'compatible', 0, 100),
('drawer', 'Kassalade (RJ11, 24 V)', 'Gaat open via de bonprinter (kabel naar de printer).', 'S''ouvre via l''imprimante à tickets.', 'Opens via the receipt printer.', 'compatible', 0, 110),
('terminal', 'SumUp Solo', 'Betaalterminal: het bedrag gaat automatisch van de kassa naar de terminal.', 'Terminal de paiement : le montant est envoyé automatiquement.', 'Card terminal: the amount is sent automatically.', 'compatible', 0, 120),
('terminal', 'Mollie-betaalterminal', 'Betaalterminal via Mollie, gekoppeld aan de kassa.', 'Terminal de paiement Mollie, relié à la caisse.', 'Mollie card terminal, linked to the till.', 'compatible', 0, 130),
('scanner', 'USB/Bluetooth QR-scanner', 'Leest lidkaarten en digitale drankkaarten sneller dan de camera.', 'Lit les cartes de membre plus vite que la caméra.', 'Reads member cards faster than the camera.', 'compatible', 0, 140),
('internet', '4G-router met simkaart', 'Reserve-internet voor als de wifi uitvalt, of voor evenementen buiten.', 'Internet de secours si le wifi tombe, ou pour les événements extérieurs.', 'Backup internet when the wifi drops, or for outdoor events.', 'compatible', 0, 150);
