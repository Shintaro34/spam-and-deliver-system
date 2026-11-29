# Spam & Deliver – Online Booking System with Inventory

## 1. Overview
Spam & Deliver is a web-based booking system for a small food-service business. Customers browse the services, see how many of each item are still in stock, pick an available date and time, and submit a reservation online. The owner and trusted staff log in to an admin area to manage bookings, stock and schedules. All data is stored in a **MySQL database**. It addresses the problem in our Project Charter: customers had to message the business to ask about availability and then wait for a reservation, which was slow and hard to manage.

## 2. Features 
- Business information and offers (REQ-01)
- Live stock status on every service: "N in stock", "Only N left", "Out of stock" (REQ-02)
- Customer information form with validation (REQ-03)
- Online booking form with service and quantity (REQ-04)
- Date and time-slot selection; full slots and closed dates are blocked (REQ-05)
- Booking confirmation with a reference code (REQ-06)
- My Bookings: customers look up and cancel pending bookings by email (REQ-07)
- Admin: confirm, cancel, restore or delete bookings (REQ-08)
- Admin: add, edit and delete services, and change stock (REQ-09)
- Admin: manage time slots, bookings per slot and closed dates (REQ-10)
- Inventory control with database transactions: out-of-stock items cannot be booked; stock is deducted on booking and returned on cancellation (REQ-11)
- Responsive layout for computer, tablet and phone (REQ-12)
- Customer, service and booking data stored in MySQL (REQ-13)
- Login for the owner and trusted staff, two roles, account lock after 5 wrong passwords (REQ-14)
- Hashed passwords, prepared SQL statements, input validation, CSRF token (REQ-15)
- Admin "Tests & Traceability" tab: automated test cases, traceability matrix, known limitations, demo tools

**Roles.** *Owner*: everything, plus add/remove staff, delete bookings and services, reset demo data. *Staff*: confirm/cancel bookings, change stock, add/edit services, manage the schedule.

## 3. Technologies and versions
- HTML5, CSS3, JavaScript (ES2020, no framework, no build step) – browser side
- PHP 8.0 or newer (developed on 8.3) with PDO – server side
- MySQL 8 / MariaDB 10.4 or newer (XAMPP includes MariaDB) – database
- Tested in current Chrome. Any modern browser should work.

## 4. Installation and setup (Windows with XAMPP)
1. Install **XAMPP** (https://www.apachefriends.org). Open the XAMPP Control Panel and press **Start** for both **Apache** and **MySQL**.
2. Copy this whole project folder to `C:\xampp\htdocs\spam-and-deliver`.
3. Configuration: the defaults match XAMPP (MySQL user `root`, empty password, database `spam_deliver`). If your MySQL password is different, open `inc/config.php` (created on first run from `inc/config.sample.php`) and change `db_user` / `db_pass`.
4. Open the setup page in your browser: type `http://localhost/spam-and-deliver/setup.php` in the address bar. If your Apache uses port 8080, type `http://localhost:8080/spam-and-deliver/setup.php` instead. (These addresses point to your own computer, so they do not work as clickable links on GitHub. Copy and paste them into your browser.) Enter the owner's name, a username and a password, then press **Create database and owner account**. This creates the database, all tables and the demo services. The page refuses to run again after that.
5. Open `http://localhost/spam-and-deliver/` (or `http://localhost:8080/spam-and-deliver/` if Apache uses port 8080). The website is running. Log in from the **Admin** link with the owner account you just created.

*Without Apache (alternative):* start MySQL in XAMPP, open a terminal in the project folder and run `C:\xampp\php\php.exe -S localhost:8000`, then open `http://localhost:8000/setup.php`.
*Command-line setup (alternative):* `php setup.php <username> "<Full Name>" <password>`.

To start again from nothing: in phpMyAdmin (`http://localhost/phpmyadmin`) drop the database `spam_deliver` and repeat step 4.

## 5. Sample accounts / test data
| Role | How to sign in | Value |
|------|----------------|-------|
| Owner | Admin link → username and password chosen in setup step 4 | chosen by the team |
| Staff | Owner adds it in Admin → Staff | chosen by the owner |
| Customer | No account. My Bookings → email used when booking | e.g. `maria@example.com` after "Add sample bookings" |

The demo menu is loaded by setup: four musubi packs, 5 pieces ₱250, 10 pieces ₱500, 20 pieces ₱1,000 and 30 pieces ₱1,500 (the stock numbers are sample values). Change the menu any time in Admin → Inventory. To restart a demo from a clean state: Admin → **Tests & Traceability** → **Reset services, bookings and schedule to demo defaults**, then optionally **Add sample bookings**.

## 6. Running the tests
Automated: log in, open **Tests & Traceability** and press **Run all tests** (26 test cases, TC-01 to TC-26). They run on a temporary SQLite database, so real bookings and stock are not changed. From the command line: `php tools/run_tests.php`. If the tab says `pdo_sqlite` is missing, open `C:\xampp\php\php.ini`, remove the `;` in front of `extension=pdo_sqlite`, and restart Apache.

Manual: MT-01 to MT-05 are listed on the same tab (responsive layout, data after restart, closed date, staff role limits, clean-machine setup). Record date, tester and result in the Portfolio.

## 7. Project structure
```
index.html          page shell: header, navigation, footer
styles.css          all styling, including the responsive rules
app.js              browser code: pages, forms, admin screens (talks to api.php)
api.php             JSON API: routes, login session, CSRF check, owner/staff permissions
setup.php           one-time installer (database, tables, demo data, owner account)
inc/db.php          database connection and transaction helper
inc/logic.php       business rules: validation, booking, stock, schedule, accounts
inc/install.php     schema loader and demo data
inc/config.sample.php  settings template (copied to inc/config.php)
database/schema.sql MySQL tables      database/DATABASE.md  ER diagram and table notes
tools/              run_tests.php, tests_lib.php (requirements + test cases), SQLite schema for tests
```
`.htaccess` files block direct web access to `inc/`, `database/` and `tools/` on Apache.

## 8. Team
Section ABJQ1, ABJI1 · Team: Steal an Hour of Our Time
- Gomonay Christian M. – Wireframes and visual design; backend and server logic; Database structure;
- Tagalogon Carl Jhon Arron D. – Wireframes and visual design; Management and client relations; frontend development
- Yu Angelou James M. – Database structure; testing and system documentation

## 9. Known limitations
- Meant for a demo on one computer (localhost). Putting it online needs hosting, HTTPS, regular backups and a stronger admin setup.
- The confirmation is shown on screen; no email or SMS is sent.
- Customers have no accounts: anyone who knows an email address can look up that customer's bookings.
- The automated tests run on SQLite; the live system uses MySQL. The SQL is the same, but the team should also run the manual tests on MySQL.
- Payments, delivery, inventory purchasing, loyalty schemes and a mobile app are out of scope (see the Project Charter).

## 10. Final version
Final commit ID: `<777ef4a>`   Date: `<11-29-2026>`

## Acknowledgements
An AI assistant (Claude, by Anthropic) was used to help draft the first version of the
code and documentation, based on our Project Charter and our requests. Our team
reviewed the work, installed and tested it on XAMPP and MySQL, fixed problems,
changed the menu and prices, set up the database, and uploaded it to GitHub.
All members are responsible for the final project. This use of AI is disclosed
according to the course policy and our signed ethics agreement.
