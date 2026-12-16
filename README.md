# TOURS — Flight Booking Practice

A flight booking simulator for aviation training. Students learn airline operations through interactive quiz simulations and seat selection exercises.

---

## Overview

TOURS helps future pilots and flight crew practice real-world booking scenarios in a safe, educational environment. Complete quizzes, select seats, and build actual aviation skills through guided simulations.

## Key Features

- Interactive Quizzes: Test your knowledge with scenario-based questions
- Seat Selection: Choose seats and learn aircraft layout
- Theme Toggle: Switch between light and dark modes
- Role-Based Access: Admins and students have different interfaces

## How to Run

1. Start the built-in web server:
   php -S localhost:8000
2. Open your browser and visit:
   http://localhost:8000

## Preview Images

The project includes pre-captured preview images in the preview-photos folder:

- preview(1).png - Light mode homepage
- preview(2).png - Dark mode homepage
- preview(3).png - Admin dashboard view
- preview(4).png - Quiz taking interface
- preview(5).png - Student profile page

![Light Mode Preview](preview-photos/preview(1).png =300x)
![Dark Mode Preview](preview-photos/preview(2).png =300x)

*Additional screenshots available in preview-photos/: preview(3).png, preview(4).png, preview(5).png*

## Screenshot Notes

If you need to capture new screenshots:
- Run php -S localhost:8000
- Visit http://localhost:8000 in your browser
- The existing images in preview-photos/ can be used as reference

## Design Highlights

- CTA buttons use a consistent yellow gradient (#FF8C00 ? #FFB800) in both themes
- The TOURS heading features a sky blue gradient (#8CC5F0, #2B7BBB)
- Admin users have restricted access - My Quizzes is hidden for them

---

Built with PHP, Materialize CSS, and a custom light/dark theme system.
