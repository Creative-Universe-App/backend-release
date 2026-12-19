<?php

namespace App\Services\Portal;

enum PortalRole: string
{
    case Admin = 'admin';
    case Member = 'member';
    case Manager = 'manager';
    case Spv = 'spv';
    case CreativeDesigner = 'creative_designer';
    case CreativeVideo = 'creative_video';
    case ContentCreator = 'content_creator';
    case CreativeVideoAnalyst = 'creative_video_analyst';
}
