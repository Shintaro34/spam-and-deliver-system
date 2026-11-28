# Database design – Spam & Deliver (MySQL)

Database name: `spam_deliver` (created by `setup.php`). Tables are created from `database/schema.sql`. Engine: InnoDB, character set utf8mb4.

## Entity relationship diagram

```mermaid
erDiagram
    customers ||--o{ bookings : "makes"
    services  ||--o{ bookings : "is booked in"
    customers { int id PK  varchar full_name  varchar phone  varchar email UK }
    services  { int id PK  varchar name  decimal price  int stock  tinyint is_active }
    bookings  { int id PK  varchar ref UK  int customer_id FK  int service_id FK  int qty  decimal unit_price  date booking_date  varchar slot_label  enum status }
    users     { int id PK  varchar username UK  varchar password_hash  enum role }
    time_slots { int id PK  varchar label UK }
    blocked_dates { date blocked_date PK }
    settings  { varchar setting_key PK  varchar setting_value }
```

## Tables

| Table | Purpose | Notes |
|-------|---------|-------|
| `users` | Owner and trusted staff accounts | `password_hash` holds a PHP `password_hash()` value, never the password. `failed_attempts` and `locked_until` support the lock after 5 wrong passwords. |
| `services` | Offers that customers can book, with live stock | Deleting a service sets `is_active = 0`, so old bookings keep their history. |
| `customers` | One row per email address | Name and phone are updated when the same customer books again. |
| `bookings` | One reservation: customer, service, quantity, date, time slot, status | `ref` is the code shown to the customer (e.g. `SD-K7M2QX`). `unit_price` is the price at the time of booking. Status: pending, confirmed, cancelled. |
| `time_slots` | Time labels shown on the booking form | Ordered by `sort_order`. |
| `blocked_dates` | Days the business is closed | |
| `settings` | Key/value settings | `max_per_slot` = bookings allowed in one time slot. |

## How stock stays correct
Booking, cancelling and restoring run inside a database **transaction**. The time slot row and the service row are locked (`SELECT … FOR UPDATE`) before stock or slot counts are checked, so two customers cannot take the last item or the last place at the same moment. If any step fails, the whole change is rolled back.
