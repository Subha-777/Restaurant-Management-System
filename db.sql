CREATE DATABASE IF NOT EXISTS restie;
USE restie;

CREATE TABLE users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(100),
    email VARCHAR(100) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    phone VARCHAR(15) NOT NULL,
    address VARCHAR(225) NOT NULL
);

CREATE INDEX idx_email ON users(email);

CREATE TABLE admin (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    email VARCHAR(100) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    profile_picture VARCHAR(255) DEFAULT 'default.png'
);

INSERT INTO admin (name, email, password)
VALUES ('admin', 'admin@restie.local', SHA2('admin123', 256));

CREATE TABLE restaurants (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    category VARCHAR(40) NOT NULL DEFAULT 'Veg & Non-Veg',
    cuisine VARCHAR(100) NOT NULL,
    description TEXT,
    location VARCHAR(150),
    rating DECIMAL(2,1) DEFAULT 4.5,
    delivery_time VARCHAR(40) DEFAULT '20–30 min',
    service_mode VARCHAR(60) DEFAULT 'Delivery,Dining Out,Nightlife',
    is_featured TINYINT(1) DEFAULT 0,
    is_new TINYINT(1) DEFAULT 0,
    is_open TINYINT(1) NOT NULL DEFAULT 1,
    closed_reason VARCHAR(255) DEFAULT NULL,
    banner_image VARCHAR(255) DEFAULT 'first.webp',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE food_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    restaurant_id INT NULL,
    food_name VARCHAR(100) NOT NULL,
    description TEXT,
    quantity INT DEFAULT 10,
    is_available TINYINT(1) DEFAULT 1,
    order_count INT DEFAULT 0,
    buying_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    price DECIMAL(10, 2) NOT NULL,
    food_image VARCHAR(255),
    CONSTRAINT fk_food_items_restaurant
        FOREIGN KEY (restaurant_id) REFERENCES restaurants(id)
        ON DELETE SET NULL
);

CREATE TABLE cart (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL,
    guest_id VARCHAR(255) NULL,
    food_item_id INT NOT NULL,
    quantity INT NOT NULL DEFAULT 1,
    price DECIMAL(10,2) NOT NULL,
    total_price DECIMAL(10,2) NOT NULL,
    added_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (food_item_id) REFERENCES food_items(id) ON DELETE CASCADE
);

CREATE TABLE orders (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL,
    food_item_id INT NOT NULL,
    quantity INT NOT NULL,
    total_price DECIMAL(10, 2) NOT NULL,
    status VARCHAR(50) NOT NULL DEFAULT 'ordered',
    payment_method VARCHAR(50) NOT NULL,
    transaction_id VARCHAR(50) NOT NULL,
    cart_name VARCHAR(50) NOT NULL,
    cvv VARCHAR(50) NOT NULL,
    order_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (food_item_id) REFERENCES food_items(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE book_tables (
    id INT AUTO_INCREMENT PRIMARY KEY,
    table_name VARCHAR(100) NOT NULL,
    table_type VARCHAR(100) NOT NULL,
    table_image VARCHAR(255) NOT NULL,
    status VARCHAR(50) DEFAULT 'available',
    price DECIMAL(10,2) NOT NULL
);

CREATE TABLE reservation (
    id INT AUTO_INCREMENT PRIMARY KEY,
    table_name VARCHAR(100),
    user_id INT NULL,
    name VARCHAR(100),
    email VARCHAR(100) NOT NULL,
    phone VARCHAR(15) NOT NULL,
    time TIME NOT NULL,
    num_guests INT NOT NULL,
    special_requests TEXT,
    date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    status VARCHAR(50) NOT NULL DEFAULT 'Available',
    price DECIMAL(10, 2) NOT NULL,
    payment_method VARCHAR(50) NOT NULL,
    transaction_id VARCHAR(50) NOT NULL,
    cart_name VARCHAR(50) NOT NULL,
    cvv VARCHAR(50) NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE feedback (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL,
    username VARCHAR(100),
    feedback TEXT NOT NULL,
    rating INT CHECK (rating BETWEEN 1 AND 5),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);

-- ==========================================
-- Seed Categorized Restaurants (8 spots)
-- ==========================================
INSERT INTO restaurants
    (name, category, cuisine, description, location, rating, delivery_time, service_mode, is_featured, is_new, is_open, closed_reason, banner_image)
VALUES
    ('Nellai Spice Courtyard', 'Non-Veg', 'Dum Biryani, South Indian & Gravies', 'Aromatic biryanis, crisp tiffins, and rich traditional gravies.', 'Tirunelveli', 4.9, '25–35 min', 'Delivery,Dining Out', 1, 0, 1, NULL, 'Biryani.webp'),
    ('Palayamkottai Grill & Tiffin', 'Veg & Non-Veg', 'Dosa, Parotta & Tandoori', 'Hot kal dosa, flaky parottas, and smoky charcoal grills.', 'Palayamkottai', 4.8, '20–30 min', 'Delivery,Dining Out', 1, 0, 1, NULL, 'dosa.webp'),
    ('Junction Express Kitchen', 'Veg & Non-Veg', 'Burgers, Wraps & Combos', 'Fast, hearty combos, loaded wraps, and crowd-favorite bites.', 'Junction', 4.7, '15–25 min', 'Delivery,Dining Out', 1, 1, 1, NULL, 'burgercombo.jpeg'),
    ('Town Heritage Dining', 'Pure Veg', 'Meals, Idly & Classic Sweets', 'Traditional dining room serving soft idlies, meals, and sweets.', 'Town', 4.8, '20–30 min', 'Delivery,Dining Out', 1, 0, 1, NULL, 'Honeypancake.jpg'),
    ('Perumalpuram Oven & Bake', 'Bakery & Desserts', 'Wood-Fired Pizza, Cakes & Pancakes', 'Freshly baked pizzas, berry cakes, and warm chocolate pancakes.', 'Perumalpuram', 4.7, '20–30 min', 'Delivery,Dining Out', 0, 1, 1, NULL, 'pizza(2).jpg'),
    ('KTC Nagar Night Lounge', 'Non-Veg', 'Shawarma, Grills & Late-Night Bites', 'Evening and night dining spot with loaded shawarmas and grilled plates.', 'KTC Nagar', 4.6, '25–40 min', 'Delivery,Nightlife', 0, 1, 1, NULL, 'chicken shawarma.jpeg'),
    ('NGO Colony Bowl & Salad Bar', 'Pure Veg', 'Salads, Bowls & Cold Treats', 'Fresh garden salads, nourishing bowls, and chilled desserts.', 'NGO Colony', 4.7, '20–30 min', 'Delivery,Dining Out', 1, 0, 1, NULL, 'chocolatecake.webp'),
    ('Mukkudal Coastal & Tandoor', 'Veg & Non-Veg', 'Parotta, Tandoori & Spiced Curries', 'Flavor-packed tandoori platters, parottas, and homestyle curries.', 'Mukkudal', 4.8, '30–40 min', 'Delivery,Dining Out', 0, 1, 0, 'Temporarily closed due to heavy rain', 'pizza.jpg');

-- ==========================================
-- A. PURE VEG — Town Heritage Dining (15 items)
-- ==========================================
INSERT INTO food_items (restaurant_id, food_name, description, quantity, is_available, order_count, buying_price, price, food_image)
SELECT r.id, v.food_name, v.description, v.quantity, 1, v.order_count, v.buying_price, v.price, v.food_image
FROM restaurants r
JOIN (
    SELECT 'Soft Idly Set (3 pcs)' AS food_name, 'Steamed fluffy idlies served with sambar and three chutneys.' AS description, 35 AS quantity, 46 AS order_count, 35.00 AS buying_price, 65.00 AS price, 'idlywithdosa.webp' AS food_image
    UNION ALL SELECT 'Ghee Roast Dosa', 'Crisp golden dosa roasted in pure ghee with podi and chutney.', 25, 41, 65.00, 120.00, 'dosa.webp'
    UNION ALL SELECT 'Masala Kal Dosa', 'Thick soft tawa dosa paired with spiced potato masala.', 25, 34, 60.00, 110.00, 'dosa.webp'
    UNION ALL SELECT 'Onion Rava Dosa', 'Crunchy semolina crepe topped with finely chopped onions.', 20, 22, 70.00, 125.00, 'dosa.webp'
    UNION ALL SELECT 'Podi Idly Tawa Fry', 'Mini idlies tossed in aromatic spice podi and ghee.', 25, 29, 50.00, 95.00, 'idlywithdosa.webp'
    UNION ALL SELECT 'Sambar Vadai (2 pcs)', 'Crisp medu vadai soaked in hot lentil sambar.', 30, 27, 40.00, 75.00, 'idlywithdosa.webp'
    UNION ALL SELECT 'Traditional Veg Meals', 'Full banana-leaf meals with rice, sambar, rasam, kootu, poriyal & curd.', 25, 52, 95.00, 160.00, 'Biryani.webp'
    UNION ALL SELECT 'Paneer Butter Masala & Roti', 'Creamy tomato-cashew paneer gravy served with two soft rotis.', 18, 25, 125.00, 210.00, 'paratha.webp'
    UNION ALL SELECT 'Vegetable Biryani & Raita', 'Fragrant basmati rice cooked with mixed vegetables and whole spices.', 20, 31, 110.00, 185.00, 'Biryani.webp'
    UNION ALL SELECT 'Curd Rice Tadka', 'Chilled creamy curd rice tempered with mustard, curry leaves & pomegranate.', 30, 19, 48.00, 90.00, 'fruitsalad.jpg'
    UNION ALL SELECT 'Fresh Fruit Bowl', 'Chilled seasonal fruits diced fresh with a hint of chaat spice.', 20, 15, 65.00, 115.00, 'fruitsalad.jpg'
    UNION ALL SELECT 'Filter Kaapi & Sweet', 'Hot frothy South Indian filter coffee served with traditional sweet.', 40, 38, 35.00, 70.00, 'Chocolate-Pancake.jpg'
    UNION ALL SELECT 'Stone Bowl Mixed Rice Bibimbap', 'Warm rice bowl arranged with seasoned veggies, egg & sesame.', 18, 37, 140.00, 230.00, 'a1(bibimpap).jpg'
    UNION ALL SELECT 'Sesame Greens & Rice Bowl', 'Colorful bowl with crisp greens, spiced toppings & savory glaze.', 18, 27, 130.00, 220.00, 'a2(bibimpap).webp'
    UNION ALL SELECT 'Herb Spaghetti & Toast', 'Savory tomato-herb pasta served with toasted bread slices.', 15, 23, 125.00, 215.00, 'a1(spaghetti).jpg'
) v
WHERE r.name = 'Town Heritage Dining';

-- ==========================================
-- B. PURE VEG — NGO Colony Bowl & Salad Bar (15 items)
-- ==========================================
INSERT INTO food_items (restaurant_id, food_name, description, quantity, is_available, order_count, buying_price, price, food_image)
SELECT r.id, v.food_name, v.description, v.quantity, 1, v.order_count, v.buying_price, v.price, v.food_image
FROM restaurants r
JOIN (
    SELECT 'Rainbow Harvest Salad' AS food_name, 'Crisp lettuce, sweet corn, bell peppers, olives & herb vinaigrette.' AS description, 20 AS quantity, 37 AS order_count, 95.00 AS buying_price, 175.00 AS price, 'Rainbow salad.jpg' AS food_image
    UNION ALL SELECT 'Garden Fresh Veg Salad', 'Crunchy cucumbers, tomatoes, carrots, sprouts & lemon dressing.', 25, 24, 80.00, 145.00, 'fruitsalad.jpg'
    UNION ALL SELECT 'Paneer Tikka Rice Bowl', 'Char-grilled paneer cubes over spiced grains and pickled onions.', 18, 33, 135.00, 220.00, 'Biryani.webp'
    UNION ALL SELECT 'Avocado & Quinoa Bowl', 'Nutritious grain bowl with creamy greens, seeds & roasted veggies.', 15, 21, 145.00, 240.00, 'Rainbow salad.jpg'
    UNION ALL SELECT 'Crispy Corn & Pepper Toss', 'Golden sweet corn kernels tossed with chili, garlic & spring onion.', 22, 28, 85.00, 150.00, 'burger.jpeg'
    UNION ALL SELECT 'Grilled Veggie Panini', 'Toasted bread layered with grilled zucchini, cheese & pesto.', 18, 19, 95.00, 165.00, 'burgercombo.jpeg'
    UNION ALL SELECT 'Veg Hakka Noodles', 'Wok-tossed noodles with julienned vegetables and soy-garlic sauce.', 20, 26, 95.00, 170.00, 'paratha.webp'
    UNION ALL SELECT 'Mushroom Pepper Stir-Fry', 'Button mushrooms sauteed with crushed black pepper and herbs.', 16, 17, 110.00, 190.00, 'Tandoori.jpeg'
    UNION ALL SELECT 'Berry & Citrus Fruit Bowl', 'Refreshing medley of sweet fruits and berries chilled to order.', 20, 22, 85.00, 155.00, 'fruitsalad.jpg'
    UNION ALL SELECT 'Peanut Butter Smoothie Bowl', 'Thick blended bowl topped with granola, banana & chia seeds.', 18, 25, 105.00, 185.00, 'strawberry-ice-cream.jpg'
    UNION ALL SELECT 'Cold Pressed Detox Juice', 'Freshly pressed greens, apple, mint & ginger tonic.', 25, 16, 65.00, 120.00, 'fruitsalad.jpg'
    UNION ALL SELECT 'Mint Lemonade Cooler', 'Chilled sparkling citrus refresher with crushed mint leaves.', 30, 20, 50.00, 95.00, 'strawberry-ice-cream.jpg'
    UNION ALL SELECT 'Savory Black Bean Noodles', 'Thick noodles coated in rich dark black bean sauce with greens.', 20, 42, 125.00, 210.00, 'a1(black bean noodles).webp'
    UNION ALL SELECT 'Pan-Tossed Black Bean Noodles', 'Glossy black bean noodles topped with crisp julienned cucumber.', 18, 31, 130.00, 220.00, 'a2(black bean noodels).jpg'
    UNION ALL SELECT 'Harvest Bibimbap Bowl', 'Vibrant veggie-packed rice bowl finished with toasted sesame seeds.', 16, 29, 135.00, 225.00, 'a2(bibimpap).webp'
) v
WHERE r.name = 'NGO Colony Bowl & Salad Bar';

-- ==========================================
-- C. NON-VEG — Nellai Spice Courtyard (16 items)
-- ==========================================
INSERT INTO food_items (restaurant_id, food_name, description, quantity, is_available, order_count, buying_price, price, food_image)
SELECT r.id, v.food_name, v.description, v.quantity, 1, v.order_count, v.buying_price, v.price, v.food_image
FROM restaurants r
JOIN (
    SELECT 'Nellai Mutton Dum Biryani' AS food_name, 'Slow-cooked spiced mutton layered with fragrant rice, raita & salna.' AS description, 18 AS quantity, 64 AS order_count, 195.00 AS buying_price, 320.00 AS price, 'Biryani.webp' AS food_image
    UNION ALL SELECT 'Chicken 65 Dum Biryani', 'Aromatic biryani topped with crisp spicy Chicken 65 pieces.', 22, 58, 155.00, 260.00, 'Biryani.webp'
    UNION ALL SELECT 'Chicken 65 Boneless', 'Deep-fried spiced chicken bites tossed with curry leaves and chili.', 25, 47, 125.00, 210.00, 'chicken shawarma.jpeg'
    UNION ALL SELECT 'Pepper Chicken Dry', 'Juicy chicken roasted with freshly crushed black pepper and shallots.', 20, 39, 140.00, 230.00, 'Tandoori.jpeg'
    UNION ALL SELECT 'Mutton Sukka Roast', 'Slow-roasted tender mutton tossed with grated coconut and spices.', 15, 36, 175.00, 290.00, 'Tandoori.jpeg'
    UNION ALL SELECT 'Nattu Kozhi Varuval', 'Country chicken dry fry cooked in traditional Nellai masala.', 14, 32, 165.00, 275.00, 'chicken shawarma.jpeg'
    UNION ALL SELECT 'Grilled Chicken Tandoori (Half)', 'Smoky bone-in chicken marinated in yogurt and tandoori spices.', 16, 44, 160.00, 265.00, 'Tandoori.jpeg'
    UNION ALL SELECT 'Egg Kothu Parotta', 'Shredded flaky parotta chopped on a hot griddle with egg & salna.', 24, 41, 100.00, 175.00, 'paratha.webp'
    UNION ALL SELECT 'Chicken Kothu Parotta', 'Classic street-style kothu parotta loaded with spiced chicken.', 20, 35, 130.00, 215.00, 'paratha.webp'
    UNION ALL SELECT 'Fish Tawa Fry', 'Seer fish slices marinated in chili-turmeric masala and pan-seared.', 12, 27, 170.00, 280.00, 'Tandoori.jpeg'
    UNION ALL SELECT 'Chicken Lollipop (6 pcs)', 'Crispy drumettes coated in tangy spicy glaze.', 20, 31, 130.00, 220.00, 'burger.jpeg'
    UNION ALL SELECT 'Double Egg Omelette Masala', 'Fluffy spiced egg omelette with onions, coriander & green chili.', 30, 18, 50.00, 95.00, 'dosa.webp'
    UNION ALL SELECT 'Creamy Chicken Tikka Masala', 'Tender spiced chicken simmered in rich tomato-cream gravy.', 18, 44, 155.00, 265.00, 'a1(chicken-tikka).jpg'
    UNION ALL SELECT 'Chicken Tikka & Rice Bowl', 'Spiced chicken tikka gravy served alongside steamed rice.', 16, 36, 145.00, 245.00, 'a2(chikken-tikka).webp'
    UNION ALL SELECT 'Malabar Parotta & Gravy', 'Flaky layered parottas paired with rich spiced curry.', 25, 39, 80.00, 140.00, 'a1(parotta).jpg'
    UNION ALL SELECT 'Butter Parotta Feast', 'Crisp golden parottas served with savory gravy and onions.', 22, 31, 88.00, 150.00, 'a2(parotta).webp'
) v
WHERE r.name = 'Nellai Spice Courtyard';

-- ==========================================
-- D. NON-VEG — KTC Nagar Night Lounge (15 items)
-- ==========================================
INSERT INTO food_items (restaurant_id, food_name, description, quantity, is_available, order_count, buying_price, price, food_image)
SELECT r.id, v.food_name, v.description, v.quantity, 1, v.order_count, v.buying_price, v.price, v.food_image
FROM restaurants r
JOIN (
    SELECT 'Loaded Chicken Shawarma' AS food_name, 'Roasted spiced chicken wrapped with garlic toum, pickles & fries.' AS description, 30 AS quantity, 55 AS order_count, 95.00 AS buying_price, 160.00 AS price, 'chicken shawarma.jpeg' AS food_image
    UNION ALL SELECT 'Mexican Chicken Shawarma Roll', 'Zesty salsa, jalapenos, cheese & tender grilled chicken in rumali.', 25, 43, 105.00, 180.00, 'chicken shawarma.jpeg'
    UNION ALL SELECT 'BBQ Chicken Wings (6 pcs)', 'Sticky smoky barbecue wings with herb dip.', 20, 37, 135.00, 225.00, 'Tandoori.jpeg'
    UNION ALL SELECT 'Peri-Peri Grilled Chicken', 'Flame-grilled chicken brushed with fiery peri-peri butter.', 18, 34, 160.00, 270.00, 'Tandoori.jpeg'
    UNION ALL SELECT 'Double Smash Chicken Burger', 'Two seared patties, melted cheese, caramelized onions & house sauce.', 20, 32, 135.00, 230.00, 'burger.jpeg'
    UNION ALL SELECT 'Crispy Chicken Popcorn Bucket', 'Bite-sized crunchy chicken chunks with spicy dip.', 25, 29, 115.00, 195.00, 'burgercombo.jpeg'
    UNION ALL SELECT 'Chicken Tikka Roll', 'Char-grilled tikka chunks rolled in soft paratha with mint chutney.', 22, 26, 105.00, 175.00, 'paratha.webp'
    UNION ALL SELECT 'Arabian Grill Platter', 'Assorted grilled chicken skewers, hummus, kuboos & garlic dip.', 12, 30, 230.00, 380.00, 'Tandoori.jpeg'
    UNION ALL SELECT 'Cheesy Loaded Fries', 'Golden fries topped with melted cheese sauce and jalapenos.', 25, 24, 85.00, 150.00, 'burgercombo.jpeg'
    UNION ALL SELECT 'Chicken Schezwan Fried Rice', 'Fiery wok-tossed rice with shredded chicken and spring onions.', 20, 22, 125.00, 210.00, 'Biryani.webp'
    UNION ALL SELECT 'Chili Garlic Chicken', 'Indo-Chinese tossed chicken in glossy chili-garlic sauce.', 18, 21, 140.00, 235.00, 'chicken shawarma.jpeg'
    UNION ALL SELECT 'Midnight Cold Coffee Shake', 'Thick iced coffee blended with cream and cocoa.', 25, 19, 75.00, 130.00, 'Chocolate-Pancake.jpg'
    UNION ALL SELECT 'Assorted Sushi Roll Platter', 'Fresh sushi rolls and nigiri served with soy dip, ginger & wasabi.', 14, 46, 240.00, 390.00, 'a3(sushi).webp'
    UNION ALL SELECT 'Chef Signature Sushi Selection', 'Platter of nigiri, maki rolls, and prawn sushi on a dark slate.', 12, 38, 260.00, 420.00, 'a1(sushi).webp'
    UNION ALL SELECT 'Midnight Black Bean Noodles', 'Bold savory noodles tossed with rich sauce and spring onions.', 20, 30, 125.00, 215.00, 'a1(black bean noodles).webp'
) v
WHERE r.name = 'KTC Nagar Night Lounge';

-- ==========================================
-- E. BAKERY & DESSERTS — Perumalpuram Oven & Bake (14 items)
-- ==========================================
INSERT INTO food_items (restaurant_id, food_name, description, quantity, is_available, order_count, buying_price, price, food_image)
SELECT r.id, v.food_name, v.description, v.quantity, 1, v.order_count, v.buying_price, v.price, v.food_image
FROM restaurants r
JOIN (
    SELECT 'Triple Chocolate Pancakes' AS food_name, 'Warm fluffy pancakes layered with milk and dark chocolate ganache.' AS description, 20 AS quantity, 48 AS order_count, 115.00 AS buying_price, 195.00 AS price, 'Chocolate-Pancake.jpg' AS food_image
    UNION ALL SELECT 'Wild Berry Cream Cake Slice', 'Soft sponge cake topped with whipped cream and fresh berry glaze.', 18, 39, 95.00, 165.00, 'berrycake.jpg'
    UNION ALL SELECT 'Classic Truffle Pastry', 'Rich chocolate cake slice finished with glossy cocoa truffle.', 22, 44, 80.00, 140.00, 'Chocolate-Pancake.jpg'
    UNION ALL SELECT 'Strawberry Swirl Ice Cream', 'Creamy strawberry scoop swirled with real fruit compote.', 30, 35, 60.00, 110.00, 'strawberry-ice-cream.jpg'
    UNION ALL SELECT 'Fudgy Walnut Brownie', 'Dense chocolate brownie baked with crunchy toasted walnuts.', 24, 31, 70.00, 125.00, 'Chocolate-Pancake.jpg'
    UNION ALL SELECT 'Blueberry Cheesecake Slice', 'Velvety baked cheesecake crowned with blueberry compote.', 15, 28, 110.00, 185.00, 'berrycake.jpg'
    UNION ALL SELECT 'Butter Croissant (2 pcs)', 'Flaky golden French-style laminated pastry.', 20, 23, 85.00, 150.00, 'Chocolate-Pancake.jpg'
    UNION ALL SELECT 'Cinnamon Sugar Churros', 'Crisp golden churros dusted with cinnamon and served with chocolate dip.', 20, 26, 90.00, 160.00, 'berrycake.jpg'
    UNION ALL SELECT 'Vanilla Bean Sundae', 'Two scoops of vanilla ice cream with nuts, wafer & chocolate syrup.', 22, 20, 80.00, 145.00, 'strawberry-ice-cream.jpg'
    UNION ALL SELECT 'Red Velvet Cupcake', 'Soft crimson velvet cupcake topped with cream cheese frosting.', 25, 25, 65.00, 115.00, 'berrycake.jpg'
    UNION ALL SELECT 'Margherita Wood-Fired Pizza', 'Crisp bakery-baked pizza with tomato sauce, herbs & melted cheese.', 14, 33, 175.00, 290.00, 'pizza.jpg'
    UNION ALL SELECT 'Garlic Herb Focaccia & Dip', 'Olive-oil baked focaccia bread with rosemary and marinara dip.', 18, 17, 85.00, 155.00, 'pizza.jpg'
    UNION ALL SELECT 'Artisan Sushi & Roll Box', 'Assorted sushi rolls and nigiri box prepared fresh.', 14, 26, 235.00, 380.00, 'a3(sushi)_2.webp'
    UNION ALL SELECT 'Baked Spaghetti & Bread', 'Oven-style spaghetti in rich red sauce with crusty bread.', 16, 24, 130.00, 220.00, 'a1(spaghetti).jpg'
) v
WHERE r.name = 'Perumalpuram Oven & Bake';

-- ==========================================
-- F. VEG & NON-VEG — Palayamkottai Grill & Tiffin (16 items)
-- ==========================================
INSERT INTO food_items (restaurant_id, food_name, description, quantity, is_available, order_count, buying_price, price, food_image)
SELECT r.id, v.food_name, v.description, v.quantity, 1, v.order_count, v.buying_price, v.price, v.food_image
FROM restaurants r
JOIN (
    SELECT 'Ghee Roast & Kal Dosa' AS food_name, 'Crisp golden dosa served with sambar and chutneys.' AS description, 25 AS quantity, 45 AS order_count, 75.00 AS buying_price, 130.00 AS price, 'dosa.webp' AS food_image
    UNION ALL SELECT 'Flaky Malabar Parotta (2 pcs)', 'Layered golden parotta served with veg or chicken salna.', 30, 42, 50.00, 95.00, 'paratha.webp'
    UNION ALL SELECT 'Chicken Dum Biryani', 'Aromatic spiced chicken biryani with raita and brinjal curry.', 20, 51, 150.00, 250.00, 'Biryani.webp'
    UNION ALL SELECT 'Paneer Tikka Masala', 'Char-grilled paneer cubes simmered in spiced tomato gravy.', 18, 28, 130.00, 215.00, 'Tandoori.jpeg'
    UNION ALL SELECT 'Tandoori Chicken Half', 'Spiced tandoori chicken roasted with smoky aromatics.', 16, 36, 155.00, 260.00, 'Tandoori.jpeg'
    UNION ALL SELECT 'Idly & Sambar Combo', 'Soft steamed idlies served hot with sambar and chutney.', 35, 33, 42.00, 80.00, 'idlywithdosa.webp'
    UNION ALL SELECT 'Egg Roast & Parotta', 'Spiced onion-tomato egg roast paired with flaky parotta.', 22, 29, 90.00, 155.00, 'paratha.webp'
    UNION ALL SELECT 'Gobi 65 Dry', 'Crispy spiced cauliflower florets tossed with curry leaves.', 24, 27, 85.00, 150.00, 'burger.jpeg'
    UNION ALL SELECT 'Chicken Shawarma Wrap', 'Juicy shawarma chicken wrapped with garlic dip and salad.', 25, 34, 90.00, 155.00, 'chicken shawarma.jpeg'
    UNION ALL SELECT 'Veg Pulao & Kurma', 'Lightly spiced vegetable pulao served with mild almond-veg kurma.', 20, 21, 100.00, 175.00, 'Biryani.webp'
    UNION ALL SELECT 'Fresh Seasonal Salad', 'Crisp garden greens, cucumber, tomato & lemon dressing.', 20, 16, 70.00, 130.00, 'Rainbow salad.jpg'
    UNION ALL SELECT 'Chocolate Pancake Stack', 'Sweet finish of warm pancakes with chocolate drizzle.', 15, 22, 100.00, 170.00, 'Chocolate-Pancake.jpg'
    UNION ALL SELECT 'Hot Broth Ramen Bowl', 'Savory noodle bowl topped with egg, greens, and tender slices.', 16, 38, 150.00, 255.00, 'a1(ramen).webp'
    UNION ALL SELECT 'Spiced Ramen Noodle Bowl', 'Rich noodle soup with seasoned toppings and fresh herbs.', 15, 29, 140.00, 240.00, 'a2(ramen).jpg'
    UNION ALL SELECT 'Street Style Parotta Combo', 'Layered parottas served hot with traditional curry.', 25, 35, 78.00, 135.00, 'a1(parotta).jpg'
    UNION ALL SELECT 'Wok Tossed Chili Noodles', 'Flavorful noodles tossed with crisp vegetables and chili sauce.', 20, 32, 110.00, 185.00, 'a1(noodels).jpeg'
) v
WHERE r.name = 'Palayamkottai Grill & Tiffin';

-- ==========================================
-- G. VEG & NON-VEG — Junction Express Kitchen (16 items)
-- ==========================================
INSERT INTO food_items (restaurant_id, food_name, description, quantity, is_available, order_count, buying_price, price, food_image)
SELECT r.id, v.food_name, v.description, v.quantity, 1, v.order_count, v.buying_price, v.price, v.food_image
FROM restaurants r
JOIN (
    SELECT 'Crispy Burger Combo' AS food_name, 'Crunchy burger served with golden fries and signature dip.' AS description, 22 AS quantity, 46 AS order_count, 125.00 AS buying_price, 210.00 AS price, 'burgercombo.jpeg' AS food_image
    UNION ALL SELECT 'Classic Cheese Burger', 'Toasted bun, melted cheese slice, crisp lettuce & mayo.', 25, 38, 90.00, 155.00, 'burger.jpeg'
    UNION ALL SELECT 'Crispy Veg Burger', 'Spiced potato-pea patty with fresh veggies and tangy sauce.', 25, 31, 75.00, 135.00, 'burger.jpeg'
    UNION ALL SELECT 'Chicken Shawarma Roll', 'Spiced roasted chicken roll with garlic sauce and crisp greens.', 28, 40, 88.00, 150.00, 'chicken shawarma.jpeg'
    UNION ALL SELECT 'Paneer Tikka Wrap', 'Grilled paneer cubes, onions & mint-garlic mayo in soft wrap.', 20, 27, 95.00, 160.00, 'paratha.webp'
    UNION ALL SELECT 'Cheese Burst Pizza', 'Loaded cheesy pizza with rich tomato-herb base.', 15, 35, 190.00, 310.00, 'pizza.jpg'
    UNION ALL SELECT 'Chicken Biryani Bowl', 'Quick-serve spiced chicken biryani with raita.', 20, 42, 145.00, 240.00, 'Biryani.webp'
    UNION ALL SELECT 'Veg Fried Rice & Manchurian', 'Fried rice paired with saucy vegetable manchurian balls.', 20, 25, 115.00, 195.00, 'Rainbow salad.jpg'
    UNION ALL SELECT 'Tandoori Chicken Tikka', 'Char-grilled boneless chicken chunks with smoky spices.', 16, 29, 150.00, 255.00, 'Tandoori.jpeg'
    UNION ALL SELECT 'Fresh Fruit & Berry Bowl', 'Light chilled fruit mix for a refreshing side or dessert.', 20, 18, 80.00, 140.00, 'fruitsalad.jpg'
    UNION ALL SELECT 'Strawberry Ice Cream Cup', 'Cool strawberry ice cream scoop to wrap up your meal.', 25, 20, 58.00, 105.00, 'strawberry-ice-cream.jpg'
    UNION ALL SELECT 'Choco Pancake Treat', 'Soft chocolate-drizzled pancakes served warm.', 16, 23, 105.00, 175.00, 'Chocolate-Pancake.jpg'
    UNION ALL SELECT 'Loaded Gourmet Hot Dog', 'Grilled sausage in a toasted bun topped with salsa, jalapenos & herbs.', 20, 41, 100.00, 175.00, 'a1(hot dog).jpg'
    UNION ALL SELECT 'Smoky Double Hot Dog', 'Hearty toasted bun loaded with spiced grill, diced veggies & sauces.', 18, 33, 110.00, 190.00, 'a2(hotdog(.webp'
    UNION ALL SELECT 'Classic Tomato Spaghetti', 'Al dente spaghetti tossed in herb-infused tomato sauce with bread.', 16, 28, 135.00, 225.00, 'a1(spaghetti).jpg'
    UNION ALL SELECT 'Chopsticks Hakka Noodles', 'Hot wok-tossed noodles with vibrant veggies and seasoning.', 22, 34, 105.00, 180.00, 'a1(noodels).jpeg'
) v
WHERE r.name = 'Junction Express Kitchen';

-- ==========================================
-- H. VEG & NON-VEG — Mukkudal Coastal & Tandoor (15 items)
-- ==========================================
INSERT INTO food_items (restaurant_id, food_name, description, quantity, is_available, order_count, buying_price, price, food_image)
SELECT r.id, v.food_name, v.description, v.quantity, 1, v.order_count, v.buying_price, v.price, v.food_image
FROM restaurants r
JOIN (
    SELECT 'Charcoal Tandoori Platter' AS food_name, 'Smoky tandoori chicken & spiced grills with mint chutney.' AS description, 14 AS quantity, 44 AS order_count, 210.00 AS buying_price, 350.00 AS price, 'Tandoori.jpeg' AS food_image
    UNION ALL SELECT 'Coastal Chicken Biryani', 'Flavorful biryani cooked with coastal spices and tender chicken.', 20, 49, 160.00, 265.00, 'Biryani.webp'
    UNION ALL SELECT 'Malabar Parotta (2 pcs)', 'Flaky layered parotta pairs great with curries or roast.', 30, 37, 50.00, 95.00, 'paratha.webp'
    UNION ALL SELECT 'Spiced Mutton Chukka', 'Tender mutton roasted with curry leaves, shallots & spices.', 14, 35, 180.00, 295.00, 'Tandoori.jpeg'
    UNION ALL SELECT 'Paneer Pepper Roast', 'Cottage cheese cubes tossed in crushed pepper and aromatic spices.', 18, 26, 125.00, 210.00, 'dosa.webp'
    UNION ALL SELECT 'Crispy Dosa & Chutney', 'Golden tawa dosa served hot with sambar and chutneys.', 25, 31, 65.00, 120.00, 'dosa.webp'
    UNION ALL SELECT 'Chicken Shawarma Plate', 'Grilled chicken slices with bread, garlic sauce & salad.', 22, 30, 110.00, 185.00, 'chicken shawarma.jpeg'
    UNION ALL SELECT 'Veg Kurma & Parotta', 'Mildly spiced mixed vegetable kurma with two parottas.', 20, 22, 95.00, 165.00, 'paratha.webp'
    UNION ALL SELECT 'Wood-Fired Pepper Pizza', 'Cheese and spiced pepper pizza baked crisp.', 14, 24, 180.00, 295.00, 'pizza.jpg'
    UNION ALL SELECT 'Crunch Burger Combo', 'Crispy patty burger with fries and dipping sauce.', 20, 28, 120.00, 205.00, 'burgercombo.jpeg'
    UNION ALL SELECT 'Rainbow Veggie Salad', 'Crisp seasonal greens and veggies with tangy dressing.', 18, 15, 85.00, 150.00, 'Rainbow salad.jpg'
    UNION ALL SELECT 'Berry & Chocolate Dessert', 'Sweet dessert treat combining rich cocoa and berry notes.', 16, 19, 95.00, 160.00, 'berrycake.jpg'
    UNION ALL SELECT 'Deluxe Sushi & Roll Platter', 'Assorted nigiri and rolled sushi served with dipping sauce.', 12, 35, 250.00, 410.00, 'a2(sushi).avif'
    UNION ALL SELECT 'Coastal Chicken Tikka Curry', 'Rich spiced tikka gravy served with warm bread.', 16, 40, 160.00, 270.00, 'a1(chicken-tikka).jpg'
    UNION ALL SELECT 'Crispy Parotta & Salna Set', 'Flaky parottas paired with rich gravy and sliced onions.', 24, 33, 82.00, 145.00, 'a2(parotta).webp'
) v
WHERE r.name = 'Mukkudal Coastal & Tandoor';

-- ==========================================
-- Seed Tables
-- ==========================================
INSERT INTO book_tables (table_name, table_type, table_image, status, price) VALUES
('C1', 'Couple Table', '1.png', 'available', 50.00),
('F1', 'Family Table', '2.jpg', 'available', 75.00),
('C2', 'Couple Table', '3.jpg', 'not available', 150.00),
('O1', 'Outdoor Table', '4.jpg', 'available', 60.00),
('C3', 'Couple Table', '5.jpg', 'available', 100.00),
('C4', 'Couple Table', '6.webp', 'available', 80.00),
('C5', 'Couple Table', '7.jpg', 'not available', 70.00),
('C6', 'Couple Table', '8.jpg', 'available', 200.00),
('F2', 'Family Table', '9.webp', 'available', 90.00),
('F3', 'Family Table', '10.jpg', 'available', 40.00),
('F4', 'Family Table', '11.jpg', 'available', 120.00),
('O2', 'Outdoor Table', '12.jpg', 'available', 110.00),
('O3', 'Outdoor Table', '13.webp', 'available', 130.00),
('O4', 'Outdoor Table', '14.webp', 'not available', 95.00),
('O5', 'Outdoor Table', '15.jpg', 'available', 160.00),
('O6', 'Outdoor Table', '16.jpg', 'not available', 180.00);

UPDATE food_items
SET food_image = 'Biryani.webp'
WHERE food_name = 'Nellai Mutton Dum Biryani';

UPDATE food_items
SET food_image = 'Biryani(2).jpeg'
WHERE food_name = 'Chicken 65 Dum Biryani';

UPDATE food_items
SET food_image = 'a1(bibimpap).jpg'
WHERE food_name = 'Traditional Veg Meals';

UPDATE food_items
SET food_image = 'a2(chikken-tikka).webp'
WHERE food_name = 'Chicken Dum Biryani';

UPDATE food_items
SET food_image = 'a1(chicken-tikka).jpg'
WHERE food_name = 'Coastal Chicken Biryani';

UPDATE food_items
SET food_image = 'a2(bibimpap).webp'
WHERE food_name = 'Vegetable Biryani & Raita';

-- Run this once in phpMyAdmin on the restie database before replacing myprofile.php.
ALTER TABLE users
    ADD COLUMN profile_image VARCHAR(255) NULL AFTER address;

ALTER TABLE orders
    ADD COLUMN refund_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    ADD COLUMN refund_status VARCHAR(30) NOT NULL DEFAULT 'Not applicable';



ALTER TABLE reservation
    ADD COLUMN created_at TIMESTAMP NULL DEFAULT NULL;

ALTER TABLE reservation
    MODIFY COLUMN created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP;

-- Run this once in phpMyAdmin on the restie database.
ALTER TABLE reservation
    ADD COLUMN refund_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    ADD COLUMN refund_status VARCHAR(30) NOT NULL DEFAULT 'Not applicable';
