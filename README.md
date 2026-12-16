# Student Attendance Management System

A web-based attendance management system built using PHP, MySQL, HTML, CSS, and JavaScript.

## Features

- Role-based login for Admin, Faculty, and Students.
- Admin dashboard and user management.
- Student and faculty management.
- Course management and faculty course assignments.
- Attendance marking, editing, and history.
- Assigned-course faculty correction request review.
- Student attendance requests, profile editing, and status updates.
- Attendance reports and analytics.
- CSV and paginated PDF report downloads, plus print-friendly reports.
- Date-range, course, and student filters.
- Daily and monthly attendance trends, course comparisons, and dashboard alerts.
- Attendance audit logging.
- Responsive user interface.

## Technology Stack

- PHP
- MySQL
- HTML5
- CSS3
- JavaScript

## Local Setup

1. Install PHP and MySQL.
2. Create a MySQL database named `attendance_db`.
3. Configure database access using environment variables.
4. Set `DB_PASSWORD` in your local environment.
5. Import the required database migrations in the correct order.
6. Configure your local PHP server and open the application.

## Security Notes

- Never upload database passwords or private credentials.
- Keep `.env` and local database backups outside Git.
- Run database migrations only after reviewing and backing up your database.
