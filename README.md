# Yumex Vehicle Management System (Carpass)

A PHP 8+ / MySQL vehicle request, approval, dispatch, and gate-monitoring system for Yumex Philippines Corporation. Designed for XAMPP locally and standard cPanel hosting.

## Modules
- End-user Authority to Use Vehicle application
- Manager approval/rejection with optional remarks
- Admin vehicle and authorized-driver assignment
- Guard Gate Out / Gate In with odometer readings and automatic trip-distance calculation
- Vehicle and driver registration
- Driver attendance (Present, Absent, On Trip, Off Duty, Leave)
- Live vehicle/driver availability dashboard
- Application and trip history

## Installation
1. Create a MySQL database and import `database.sql`.
2. Copy `config.example.php` to `config.php` and enter database credentials.
3. Upload the project to XAMPP `htdocs/Carpass` or your cPanel subfolder.
4. Open `http://localhost/Carpass/install.php` (or your hosted URL) and create the first Super Admin.
5. Delete or restrict `install.php` after setup.
6. Sign in and create user accounts for employees, managers, Admin, and Guard.

## Requirements
- PHP 8.0 or later
- MySQL 5.7+ / MariaDB 10.4+
- PDO MySQL extension
- Apache with PHP (XAMPP or cPanel)

## Security notes
- Passwords are stored using PHP password hashing.
- Forms use CSRF tokens and prepared SQL statements.
- Role checks are enforced on server-side actions.
- Configure HTTPS before production use.
- Change default hosting permissions and keep database backups.

## Roles
- `superadmin`: user and system administration
- `user`: submit and track own applications
- `manager`: review applications assigned to the manager
- `admin`: assign vehicles/drivers, maintain fleet, monitor trips and reports
- `guard`: record Gate Out and Gate In readings

The system uses the uploaded Authority to Use Vehicle form as its application layout: Requesting Division/Department, Date of Application, From, To, Purpose/Remarks, Departure Time, Gasoline, Oil, Others, and Prepared By. Admin completes Authorized Driver, Car Name, and Plate No.; Guard records departure/arrival times and odometer readings.
