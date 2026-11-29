<?php

namespace App;

enum UserRole: string
{
    case Staff = 'staff';
    case Admin = 'admin';
    case Design = 'design';
    case Typist = 'typist';
    case Production = 'production';
    case Finance = 'finance';
    case Sales = 'sales';
    case Warehouse = 'warehouse';
    case HR = 'hr';
    case Retail = 'retail';
    case Operations = 'operations';

}
