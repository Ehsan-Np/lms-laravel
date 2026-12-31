<?php

namespace App\Services;

use App\Models\Announcement;
use App\Models\OrganizationMembership;

class AnnouncementPublisher
{
    public function dispatch(Announcement $announcement, NotificationDispatcher $dispatcher): int
    {
        $roles = array_values(array_unique($announcement->audience ?? []));
        $targetRoles = $roles;
        if (in_array('staff', $roles, true)) {
            $targetRoles = array_merge($targetRoles, ['teacher', 'staff', 'finance', 'organization_admin', 'school_manager']);
        }
        $members = OrganizationMembership::where('organization_id', $announcement->organization_id)->activeAt()->whereHas('user', fn ($q) => $q->where('status', 'active'))->whereIn('role_key', array_unique($targetRoles))->with('user')->get();
        $byUser = [];
        foreach ($members as $membership) {
            if (! $membership->user || ! $membership->user->isActive()) {
                continue;
            }$key = $membership->user_id;
            $actual = $membership->role_key === 'guardian' ? 'guardian' : ($membership->role_key === 'student' ? 'student' : 'user');
            $priority = ['user' => 0, 'student' => 1, 'guardian' => 2];
            if (! isset($byUser[$key]) || $priority[$actual] > $priority[$byUser[$key][1]]) {
                $byUser[$key] = [$membership->user, $actual];
            }
        }
        foreach ($byUser as [$user,$audience]) {
            $dispatcher->notify($user, $announcement->organization, 'announcement.published', $announcement->title, $announcement->body, ['announcement_id' => $announcement->id], $audience, $announcement->channels ?: null);
        }

        return count($byUser);
    }
}
