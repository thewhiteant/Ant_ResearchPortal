# Ant Research Portal

Ant Research Portal is a personal, web-based research document management portal built with PHP, MySQL, CSS, and JavaScript. It provides a simple interface for uploading PDF papers, searching research documents, managing personal notes, and organizing work within a local XAMPP environment.

## Features

- User login with session-based authentication
- Upload, edit, and delete PDF research papers
- Search documents by title, description, or author
- Add and delete personal notes
- View and manage uploaded research files
- Responsive interface with dark-mode support
- Automatic redirection to the portal entry screen

## Technology Stack

- **Backend:** PHP
- **Database:** MySQL / MariaDB
- **Frontend:** HTML, CSS, JavaScript
- **Local server:** XAMPP (Apache + MariaDB)
- **Document format:** PDF

## Project Structure

```text
Ant_ResearchPortal/
├── AI UPdated/       # Alternative interface styles and files
├── Assets/           # Logos, icons, and document preview images
├── Backend/          # Uploaded documents (created or used at runtime)
├── Frontend/
│   ├── css/          # Stylesheets
│   ├── js/           # JavaScript behavior
│   ├── Main.php      # Portal introduction screen
│   ├── login.php     # Login page
│   ├── home.php      # Main research dashboard
│   ├── upload.php    # Upload and edit papers
│   └── server.php    # Database connection
├── databse.sql       # MySQL database schema
├── helper.php        # Authentication request handler
└── index.php         # Redirect to the portal entry screen
```

## Requirements

- XAMPP or another Apache/PHP/MySQL environment
- PHP 7.4 or newer
- MySQL or MariaDB
- A modern web browser

## Installation

1. Clone the repository:

   ```bash
   git clone https://github.com/thewhiteant/Ant_ResearchPortal.git
   ```

2. Move the project folder into XAMPP's `htdocs` directory:

   ```text
   C:\xampp\htdocs\Ant_ResearchPortal
   ```

3. Start **Apache** and **MySQL** from the XAMPP Control Panel.

4. Create a database named `rpdatabase`:

   ```sql
   CREATE DATABASE rpdatabase;
   ```

5. Import `databse.sql` using phpMyAdmin or the MySQL command line:

   ```bash
   mysql -u root rpdatabase < databse.sql
   ```

   The included SQL file creates the `auth`, `documets`, and `notes` tables.

6. Confirm that `Frontend/server.php` matches your local database settings:

   ```php
   $servername = "localhost";
   $username = "root";
   $password = "";
   $database = "rpdatabase";
   ```

7. Open the application in a browser:

   ```text
   http://localhost/Ant_ResearchPortal/
   ```

## Usage

1. Open the login page through the portal entry screen.
2. Sign in with a valid account from the `auth` table.
3. Upload a PDF and add a title and description.
4. Search the dashboard to find documents.
5. Edit or delete papers that belong to the logged-in user.
6. Use the notes panel to add or remove notes.

> The repository includes a sample `AdminUser` account in `databse.sql`. Change or remove test credentials before exposing the application outside a local development environment.

## Database Overview

| Table | Purpose |
|---|---|
| `auth` | Stores users and account information |
| `documets` | Stores research paper metadata |
| `notes` | Stores notes associated with users |

## Security Notes

This project is intended as a learning/local personal portal. Before production use, the authentication and file-management implementation should be hardened by:

- Replacing SHA-256-only password handling with PHP password hashing APIs
- Restricting upload storage and validating file content
- Using consistent prepared statements for all database operations
- Adding CSRF protection and stronger session controls
- Restricting access to all user-specific actions

## Author

Created by [thewhiteant](https://github.com/thewhiteant).
